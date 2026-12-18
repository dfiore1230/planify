<?php

namespace App\Services\Email\Providers;

use App\Services\Email\EmailMessage;
use App\Services\Email\EmailProviderInterface;
use App\Services\Email\EmailProviderSendResult;
use App\Services\Email\EmailProviderWebhookResult;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class LaravelMailProvider implements EmailProviderInterface
{
    public function sendBatch(array $messages): EmailProviderSendResult
    {
        $accepted = 0;
        $failed = 0;
        $details = [];

        foreach ($messages as $message) {
            try {
                $this->sendMessage($message);
                $accepted++;
            } catch (\Throwable $e) {
                $failed++;
                $details[] = ['error' => $e->getMessage()];
            }
        }

        return new EmailProviderSendResult($accepted, $failed, $details);
    }

    public function validateFromAddress(string $fromEmail): bool
    {
        return (bool) filter_var($fromEmail, FILTER_VALIDATE_EMAIL);
    }

    public function parseWebhook(Request $request): EmailProviderWebhookResult
    {
        abort(403, 'The Laravel mail provider does not support authenticated webhooks.');
    }

    public function syncSuppressions(array $emails, string $reason): void
    {
        // SMTP mailers do not provide suppression APIs.
    }

    private function sendMessage(EmailMessage $message): void
    {
        $sent = Mail::send([], [], function ($mail) use ($message) {
            $mail->to($message->toEmail, $message->toName ?? null)
                ->from($message->fromEmail, $message->fromName ?? null)
                ->subject($message->subject);

            if ($message->replyTo) {
                $mail->replyTo($message->replyTo);
            }

            if ($message->html) {
                $mail->html($message->html);
            }
            if ($message->text) {
                $mail->text($message->text);
            }

            $headers = $mail->getHeaders();

            foreach ($message->headers as $key => $value) {
                if ($value === null || $value === '') {
                    continue;
                }

                $headers->addTextHeader($key, (string) $value);
            }
        });
        if ($sent === null) {
            throw new \RuntimeException('Laravel mail did not send the message.');
        }
    }
}
