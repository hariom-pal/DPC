<?php

declare(strict_types=1);

namespace App\Enums;

use App\Support\EnumLabel;

/**
 * Every feature flag in the system, as a type (architect ruling,
 * 2026-08-13).
 *
 * Business logic asks `Feature::Hrms->enabled()`, never
 * `config('features.hrms')`. The difference matters: a mistyped config key
 * returns null, which is falsy, so an integration would silently switch off
 * and nothing would fail — the worst possible failure mode for a flag whose
 * whole job is to be trustworthy. A mistyped enum case is a fatal error.
 *
 * Adding a flag means adding a case here and a line in `config/features.php`.
 * The admin Integration Status screen enumerates these cases, so a new flag
 * appears there automatically rather than needing to be registered twice.
 */
enum Feature: string
{
    case Hrms = 'hrms';
    case CscDigiSign = 'csc_digisign';
    case SmsGateway = 'sms_gateway';
    case EmailGateway = 'email_gateway';
    case S3Storage = 's3_storage';
    case LgdSync = 'lgd_sync';
    case Notifications = 'notifications';
    case UidaiAadhaarOtp = 'uidai_aadhaar_otp';
    case DigiLocker = 'digilocker';

    public function enabled(): bool
    {
        return (bool) config('features.'.$this->value);
    }

    public function disabled(): bool
    {
        return ! $this->enabled();
    }

    /**
     * The environment variable that controls this flag, shown on the
     * Integration Status screen so an operator can act on what they see.
     */
    public function envKey(): string
    {
        return 'FEATURE_'.strtoupper($this->value);
    }

    public function label(): string
    {
        return EnumLabel::get('feature.'.$this->value);
    }

    /**
     * What the system does while this flag is off. Documented per flag
     * because "disabled" must never mean "broken" — every integration has a
     * defined degraded mode, and this is where it is stated.
     */
    public function fallbackBehaviour(): string
    {
        return EnumLabel::get('feature_fallback.'.$this->value);
    }

    /**
     * Whether this integration is a hard external dependency that is not
     * available yet. Used by the Integration Status screen to distinguish
     * "switched off" from "cannot be switched on yet".
     */
    public function awaitingExternalApi(): bool
    {
        return match ($this) {
            self::Hrms, self::CscDigiSign, self::DigiLocker => true,
            default => false,
        };
    }

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        return self::cases();
    }
}
