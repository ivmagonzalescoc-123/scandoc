<?php

namespace App\Mail;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * Sends email from a Gmail account over HTTPS, with Google OAuth. The host
 * blocks the usual mail ports on its free plan.
 */
class GmailTransport extends AbstractTransport
{
    /**
     * @param  array{client_id: ?string, client_secret: ?string, refresh_token: ?string}  $credentials
     */
    public function __construct(private readonly array $credentials)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $accessToken = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
            'client_id' => $this->credentials['client_id'],
            'client_secret' => $this->credentials['client_secret'],
            'refresh_token' => $this->credentials['refresh_token'],
            'grant_type' => 'refresh_token',
        ])->throw()->json('access_token');

        Http::withToken($accessToken)->timeout(15)->post('https://gmail.googleapis.com/gmail/v1/users/me/messages/send', [
            'raw' => rtrim(strtr(base64_encode($message->toString()), '+/', '-_'), '='),
        ])->throw();
    }

    public function __toString(): string
    {
        return 'gmail';
    }
}
