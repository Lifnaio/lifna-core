<?php

declare(strict_types=1);

namespace App\Enums;

/** The kinds of incident a person can be told about, in the order the settings page lists them. */
enum IncidentCategory: string
{
    case Availability = 'availability';
    case Deployments = 'deployments';
    case Backups = 'backups';
    case Security = 'security';
    case Infrastructure = 'infrastructure';
    case Limits = 'limits';
    case Certificates = 'certificates';
    case Billing = 'billing';

    public function label(): string
    {
        return match ($this) {
            self::Availability => 'Sites that stop responding',
            self::Deployments => 'Failed deployments',
            self::Backups => 'Failed or overdue backups',
            self::Security => 'Urgent security updates',
            self::Infrastructure => 'Server problems',
            self::Limits => 'Usage limits',
            self::Certificates => 'SSL certificates',
            self::Billing => 'Billing',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Availability => 'Production fails its health check twice in a row.',
            self::Deployments => 'A deployment to Production, or setting up a new site, did not finish.',
            self::Backups => 'Production was not backed up overnight.',
            self::Security => 'A critical or high severity update is waiting for your review.',
            self::Infrastructure => 'A server is offline, or short of disk or memory.',
            self::Limits => 'A site is over its storage or usage limit.',
            self::Certificates => 'A certificate could not be issued or renewed.',
            self::Billing => 'A payment failed, or a site needs billing to stay live.',
        };
    }

    /** Minutes an incident must last before it is pushed, so a blip that fixes itself wakes nobody. */
    public function settleMinutes(): int
    {
        return match ($this) {
            // Health checks run every five minutes, so this spans two of them.
            self::Availability => 6,
            // An update that Lifna can merge by itself passes through "ready for review" first.
            self::Security => 5,
            default => 0,
        };
    }
}
