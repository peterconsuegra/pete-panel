<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

/**
 * A one-time sign-in code for Pete Panel (two-factor by email).
 */
class LoginCodeMail extends Mailable
{
    public function __construct(
        public string $code,
        public int $minutes,
        public string $purpose,   // "sign in", "turn on two-factor", "turn off two-factor"
        public string $ip,
        public string $server,
        private string $fromAddress,
        private string $fromName
    ) {
    }

    public function build(): self
    {
        return $this->from($this->fromAddress, $this->fromName)
            ->subject("[Pete Panel] Your code: {$this->code}" . ($this->server !== '' ? " ({$this->server})" : ''))
            ->view('emails.login_code')
            ->text('emails.login_code_text');
    }
}
