<?php

namespace Tests\Integration;

use App\Models\Event;
use App\Models\Sale;
use App\Models\SaleTicket;
use App\Models\SaleTicketEntry;
use App\Models\Ticket;
use App\Models\User;
use App\Utils\UrlUtils;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MySqlTicketScanConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('PLANIFY_TEST_MYSQL') !== '1') {
            $this->markTestSkipped('Set PLANIFY_TEST_MYSQL=1 with a disposable MySQL test database.');
        }

        $this->assertSame('mysql', DB::connection()->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME));
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'The MySQL concurrency test requires pcntl and posix.');
        $this->withoutMiddleware();
    }

    public function test_parallel_web_and_api_scans_only_admit_once(): void
    {
        $event = Event::factory()->create();
        $user = $event->user;
        $fixtureUserIds = $event->roles()->pluck('roles.user_id')->push($user->id)->unique()->all();
        $ticket = Ticket::factory()->create(['event_id' => $event->id]);
        $sale = Sale::factory()->create(['event_id' => $event->id]);
        $saleTicket = SaleTicket::factory()->create(['sale_id' => $sale->id, 'ticket_id' => $ticket->id, 'quantity' => 1]);
        $entry = SaleTicketEntry::factory()->create(['sale_ticket_id' => $saleTicket->id]);
        $eventId = UrlUtils::encodeId($event->id);
        $workers = [];
        $locked = false;

        try {
            DB::purge();

            foreach (['api', 'web'] as $path) {
                $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if ($sockets === false) {
                    throw new \RuntimeException('Unable to create worker sockets.');
                }

                $pid = pcntl_fork();
                if ($pid === -1) {
                    fclose($sockets[0]);
                    fclose($sockets[1]);
                    throw new \RuntimeException('Unable to start a scan worker.');
                }

                if ($pid === 0) {
                    fclose($sockets[0]);
                    foreach ($workers as $worker) {
                        fclose($worker['socket']);
                    }
                    $this->runScanWorker($sockets[1], $path, $entry->secret, $eventId, $user);
                }

                fclose($sockets[1]);
                stream_set_timeout($sockets[0], 20);
                $workers[$path] = ['pid' => $pid, 'socket' => $sockets[0], 'reaped' => false];
            }

            foreach ($workers as $worker) {
                $this->assertSame('READY', $this->readWorkerLine($worker['socket']));
            }

            // Hold the row until both workers have read it and are ready to update.
            DB::beginTransaction();
            $locked = true;
            SaleTicketEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();

            foreach ($workers as $worker) {
                fwrite($worker['socket'], "GO\n");
            }
            foreach ($workers as $worker) {
                $this->assertSame('UPDATING', $this->readWorkerLine($worker['socket']));
            }

            DB::commit();
            $locked = false;
            $responses = [];
            foreach ($workers as $path => &$worker) {
                $responses[$path] = json_decode($this->readWorkerLine($worker['socket']), true, 512, JSON_THROW_ON_ERROR);
                pcntl_waitpid($worker['pid'], $status);
                $worker['reaped'] = true;
                $this->assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'Scan worker failed.');
            }
            unset($worker);

            $this->assertSame(200, $responses['web']['status']);
            $this->assertContains($responses['api']['status'], [201, 409]);
            $apiAdmitted = $responses['api']['status'] === 201;
            $webAdmitted = $responses['web']['status'] === 200 && ! array_key_exists('error', $responses['web']['body']);
            $this->assertSame(1, (int) $apiAdmitted + (int) $webAdmitted);
            if ($apiAdmitted) {
                $this->assertSame(__('messages.already_marked_as_used'), $responses['web']['body']['error'] ?? null);
            } else {
                $this->assertSame(409, $responses['api']['status']);
                $this->assertSame('already_used', $responses['api']['body']['code'] ?? null);
            }
            $this->assertNotNull($entry->fresh()->scanned_at);
            $this->assertSame(1, $saleTicket->entries()->count());
        } finally {
            if ($locked) {
                DB::rollBack();
            }
            foreach ($workers as $worker) {
                fclose($worker['socket']);
                if (! $worker['reaped'] && pcntl_waitpid($worker['pid'], $status, WNOHANG) === 0) {
                    posix_kill($worker['pid'], SIGTERM);
                    pcntl_waitpid($worker['pid'], $status);
                }
            }
            User::whereKey($fixtureUserIds)->delete();
        }
    }

    private function runScanWorker($socket, string $path, string $secret, string $eventId, User $user): never
    {
        stream_set_timeout($socket, 20);

        try {
            DB::purge();
            $triggered = false;
            DB::listen(function (QueryExecuted $query) use ($socket, $secret, &$triggered) {
                if (! $triggered
                    && str_starts_with(strtolower(ltrim($query->sql)), 'select')
                    && str_contains($query->sql, 'sale_ticket_entries')
                    && in_array($secret, $query->bindings, true)) {
                    $triggered = true;
                    fwrite($socket, "READY\n");
                    if ($this->readWorkerLine($socket) !== 'GO') {
                        throw new \RuntimeException('Worker did not receive the start signal.');
                    }
                }
            });
            DB::connection()->beforeExecuting(function (string $sql) use ($socket) {
                if (str_starts_with(strtolower(ltrim($sql)), 'update') && str_contains($sql, 'sale_ticket_entries')) {
                    fwrite($socket, "UPDATING\n");
                }
            });
            $this->actingAs($user);
            $url = $path === 'api' ? '/api/tickets/scan' : route('ticket.scanned', [$eventId, $secret]);
            $response = $this->postJson($url, ['code' => $secret, 'event_id' => $eventId]);
            fwrite($socket, json_encode(['status' => $response->status(), 'body' => $response->json()], JSON_THROW_ON_ERROR) . "\n");
            fclose($socket);
            exit(0);
        } catch (\Throwable $exception) {
            fwrite($socket, json_encode(['error' => $exception->getMessage()], JSON_THROW_ON_ERROR) . "\n");
            fclose($socket);
            exit(1);
        }
    }

    private function readWorkerLine($socket): string
    {
        $line = fgets($socket);
        if ($line === false) {
            throw new \RuntimeException('Scan worker disconnected or timed out.');
        }

        return trim($line);
    }
}
