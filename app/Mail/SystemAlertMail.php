<?php

namespace App\Mail;

use App\Models\SystemAlert;
use Illuminate\Mail\Mailable;

/**
 * A critical system notification (one alert, or a digest of one run's alerts).
 */
class SystemAlertMail extends Mailable
{
    /**
     * @param list<SystemAlert> $alerts
     */
    public function __construct(
        public string $subjectLine,
        public array $alerts,
        public string $server,
        public string $panelUrl,
        private string $fromAddress,
        private string $fromName
    ) {
    }

    public function build(): self
    {
        return $this->from($this->fromAddress, $this->fromName)
            ->subject($this->subjectLine)
            ->view('emails.system_alert')
            ->text('emails.system_alert_text');
    }
}
