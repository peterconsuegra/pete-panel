<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One critical event for the admin (see App\Services\AdminNotifier).
 */
class SystemAlert extends Model
{
    public const TYPE_SSL_RENEWAL   = 'ssl_renewal_failed';
    public const TYPE_SSL_BLOCKED   = 'ssl_renewal_blocked';
    public const TYPE_FILE          = 'suspicious_file';
    public const TYPE_ATTACK        = 'attack';
    public const TYPE_LOGIN_LOCKOUT = 'login_lockout';
    public const TYPE_TEST          = 'test';

    /** Each type, the setting that turns its emails on and how the panel names it. */
    public const TYPES = [
        self::TYPE_SSL_RENEWAL   => ['setting' => 'ssl',     'label' => 'SSL renewal failed'],
        self::TYPE_SSL_BLOCKED   => ['setting' => 'ssl',     'label' => 'SSL renewals cannot run'],
        self::TYPE_FILE          => ['setting' => 'files',   'label' => 'Suspicious file'],
        self::TYPE_ATTACK        => ['setting' => 'attacks', 'label' => 'Attack blocked by the firewall'],
        self::TYPE_LOGIN_LOCKOUT => ['setting' => 'logins',  'label' => 'Panel login locked out'],
        self::TYPE_TEST          => ['setting' => null,      'label' => 'Test'],
    ];

    protected $table = 'system_alerts';

    protected $fillable = [
        'type', 'severity', 'fingerprint', 'title', 'body', 'context', 'site_id',
        'emailed_at', 'email_error', 'resolved_at',
    ];

    protected $casts = [
        'context'     => 'array',
        'emailed_at'  => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('resolved_at');
    }

    public function label(): string
    {
        return self::TYPES[$this->type]['label'] ?? $this->type;
    }
}
