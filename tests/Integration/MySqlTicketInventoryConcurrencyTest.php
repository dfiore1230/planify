<?php

namespace Tests\Integration;

use App\Models\Event;
use App\Models\Sale;
use App\Models\SaleTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Services\TicketInventory;
use App\Utils\UrlUtils;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MySqlTicketInventoryConcurrencyTest extends TestCase
{
    public function test_parallel_reservations_cannot_oversell_combined_inventory(): void
    {
        if (getenv('PLANIFY_TEST_MYSQL') !== '1') {
            $this->markTestSkipped('Set PLANIFY_TEST_MYSQL=1 with a disposable MySQL test database.');
        }
        $this->assertSame('mysql', DB::connection()->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME));
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'));

        $event = Event::factory()->create(['total_tickets_mode' => 'combined']);
        $userIds = $event->roles()->pluck('roles.user_id')->push($event->user_id)->unique()->all();
        $tickets = [
            Ticket::factory()->create(['event_id' => $event->id, 'quantity' => 1, 'sold' => '{}']),
            Ticket::factory()->create(['event_id' => $event->id, 'quantity' => 1, 'sold' => '{}']),
        ];
        $workers = [];
        $locked = false;

        try {
            DB::purge();
            foreach ($tickets as $ticket) {
                $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if ($sockets === false) {
                    throw new \RuntimeException('Unable to create worker sockets.');
                }
                $pid = pcntl_fork();
                if ($pid === -1) {
                    fclose($sockets[0]);
                    fclose($sockets[1]);
                    throw new \RuntimeException('Unable to start a reservation worker.');
                }
                if ($pid === 0) {
                    fclose($sockets[0]);
                    foreach ($workers as $worker) {
                        fclose($worker['socket']);
                    }
                    $this->runWorker($sockets[1], $event->id, $ticket->id);
                }
                fclose($sockets[1]);
                stream_set_timeout($sockets[0], 20);
                $workers[] = ['pid' => $pid, 'socket' => $sockets[0], 'reaped' => false];
            }

            foreach ($workers as $worker) {
                $this->assertSame('READY', $this->readLine($worker['socket']));
            }
            DB::beginTransaction();
            $locked = true;
            Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            foreach ($workers as $worker) {
                fwrite($worker['socket'], "GO\n");
            }
            foreach ($workers as $worker) {
                $this->assertSame('LOCKING', $this->readLine($worker['socket']));
            }
            DB::commit();
            $locked = false;

            $results = [];
            foreach ($workers as &$worker) {
                $results[] = $this->readLine($worker['socket']);
                pcntl_waitpid($worker['pid'], $status);
                $worker['reaped'] = true;
                $this->assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
            }
            unset($worker);
            sort($results);
            $this->assertSame(['reserved', 'sold_out'], $results);
            $this->assertSame(1, $event->sales()->count());
            $this->assertSame(1, $event->fresh()->getTotalTicketsSold('2026-12-16'));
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
            User::whereKey($userIds)->delete();
        }
    }

    private function runWorker($socket, int $eventId, int $ticketId): never
    {
        try {
            DB::purge();
            stream_set_timeout($socket, 20);
            $event = Event::findOrFail($eventId);
            fwrite($socket, "READY\n");
            if ($this->readLine($socket) !== 'GO') {
                throw new \RuntimeException('Worker did not receive the start signal.');
            }
            DB::connection()->beforeExecuting(function (string $sql) use ($socket) {
                if (str_starts_with(strtolower(ltrim($sql)), 'select')
                    && str_contains(strtolower($sql), 'for update')
                    && str_contains($sql, 'events')) {
                    fwrite($socket, "LOCKING\n");
                }
            });
            $sale = app(TicketInventory::class)->reserve(
                $event,
                [UrlUtils::encodeId($ticketId) => 1],
                '2026-12-16',
                function ($lockedEvent, $quantities) {
                    $sale = Sale::factory()->create(['event_id' => $lockedEvent->id, 'event_date' => '2026-12-16']);
                    foreach ($quantities as $id => $quantity) {
                        SaleTicket::factory()->create(['sale_id' => $sale->id, 'ticket_id' => $id, 'quantity' => $quantity]);
                    }
                    return $sale;
                }
            );
            fwrite($socket, ($sale ? 'reserved' : 'sold_out') . "\n");
            fclose($socket);
            exit(0);
        } catch (\Throwable $exception) {
            fwrite($socket, 'ERROR: ' . $exception->getMessage() . "\n");
            fclose($socket);
            exit(1);
        }
    }

    private function readLine($socket): string
    {
        $line = fgets($socket);
        if ($line === false) {
            throw new \RuntimeException('Reservation worker disconnected or timed out.');
        }
        return trim($line);
    }
}
