<?php

declare(strict_types=1);

namespace App\Services\Legal;

/**
 * Who does what, and the service levels Lifna works to. The public page, the terms and the page where people agree to
 * them all read it, so a figure can't say one thing in the contract and another in the marketing.
 *
 * A change here changes the contract: move lifna.legal.terms_version with it.
 */
class ServiceCommitments
{
    public const string SUPPORT_HOURS = 'Monday to Friday, 9am to 5pm UK time, except public holidays in England';

    public const int URGENT_REPLY_HOURS = 4;

    public const int REPLY_WORKING_DAYS = 2;

    public const int MAINTENANCE_NOTICE_WORKING_DAYS = 3;

    public const int PRICE_NOTICE_DAYS = 30;

    /** @return list<array{area: string, lifna: string, you: string, provider: string}> */
    public function responsibilities(): array
    {
        return [
            [
                'area' => 'The server',
                'lifna' => 'Creates it, sets it up for Drupal and shows how full it is',
                'you' => 'Choose the size and region, and move to a bigger one when it fills up',
                'provider' => 'Runs the hardware, network and data centre',
            ],
            [
                'area' => 'Operating system',
                'lifna' => 'Turns on daily Ubuntu security updates, and a restart when one needs it',
                'you' => 'Nothing day to day',
                'provider' => '—',
            ],
            [
                'area' => 'PHP and the web server',
                'lifna' => 'Builds the images your sites run on and moves sites to newer ones',
                'you' => 'Choose a PHP version your code supports',
                'provider' => '—',
            ],
            [
                'area' => 'Drupal core and modules',
                'lifna' => 'Checks live sites against security advisories every night, and prepares and tests updates',
                'you' => 'Review changes, plan major upgrades and decide what goes live',
                'provider' => '—',
            ],
            [
                'area' => 'Your code',
                'lifna' => 'Builds and deploys it from Git',
                'you' => 'Write it, test it, fix it, and hold the licences it needs',
                'provider' => '—',
            ],
            [
                'area' => 'Backups',
                'lifna' => 'Backs up each live site’s database and public files, encrypts them and lets you restore them',
                'you' => 'Check that a restore gives you what you need, and keep your own copy of private files and anything you can’t afford to lose',
                'provider' => 'Keeps its own daily copies of the whole server',
            ],
            [
                'area' => 'Domains and email',
                'lifna' => 'Issues and renews the HTTPS certificate once your domain points to the server',
                'you' => 'Own and renew the domain, set its DNS and run your mailboxes',
                'provider' => '—',
            ],
            [
                'area' => 'Access',
                'lifna' => 'Secures the Lifna dashboard, and asks everyone for two-factor sign-in',
                'you' => 'Decide who joins your team, remove people who leave, and keep Drupal accounts, passwords and keys safe',
                'provider' => '—',
            ],
            [
                'area' => 'Content and visitors’ data',
                'lifna' => 'Processes the data in your site only to provide the service',
                'you' => 'Make sure the content is lawful, and publish your own privacy and cookie notices',
                'provider' => '—',
            ],
            [
                'area' => 'Availability',
                'lifna' => 'Checks live sites and emails you when one stops answering',
                'you' => 'Decide how much downtime the site can stand, and plan for it',
                'provider' => 'Stands behind its own service terms',
            ],
        ];
    }

    /** @return list<array{title: string, promise: string, detail: string}> */
    public function serviceLevels(): array
    {
        $keep = fn (string $tier): int => config()->integer("lifna.backup.retention.{$tier}");

        return [
            ['title' => 'Support hours', 'promise' => self::SUPPORT_HOURS . '.', 'detail' => 'There is no support in the evening, at night or at weekends.'],
            [
                'title' => 'Urgent problems',
                'promise' => 'A first reply within ' . self::URGENT_REPLY_HOURS . ' support hours.',
                'detail' => 'Urgent means a live site is down, or you suspect a security problem. We work on it during support hours and update you at least once each working day.',
            ],
            [
                'title' => 'Everything else',
                'promise' => 'A first reply within ' . self::REPLY_WORKING_DAYS . ' working days.',
                'detail' => 'We can’t promise how long a fix takes, because that depends on the cause.',
            ],
            [
                'title' => 'Backups',
                'promise' => 'Every live site, every night, starting at 02:00 UTC.',
                'detail' => "The database and public files. We keep backups from the last {$keep('daily')} days, plus {$keep('weekly')} weekly and {$keep('monthly')} monthly ones as the site gets older. You can restore one yourself at any time.",
            ],
            [
                'title' => 'Planned maintenance',
                'promise' => 'At least ' . self::MAINTENANCE_NOTICE_WORKING_DAYS . ' working days’ notice by email.',
                'detail' => 'This applies when we expect a live site to be unavailable for more than 10 minutes. Urgent security fixes can’t always wait, so we may tell you afterwards. Automatic updates can restart a site or server briefly overnight, without notice.',
            ],
            [
                'title' => 'Price and terms changes',
                'promise' => 'At least ' . self::PRICE_NOTICE_DAYS . ' days’ notice by email.',
                'detail' => 'This covers the Lifna plan and these terms. Server prices follow what the provider charges.',
            ],
            [
                'title' => 'Uptime',
                'promise' => 'No guaranteed percentage.',
                'detail' => 'Each site runs on one server, which depends on Hetzner. If a site must never be offline, Lifna is not the right fit today.',
            ],
        ];
    }
}
