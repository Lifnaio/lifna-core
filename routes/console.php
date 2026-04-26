<?php

use Illuminate\Support\Facades\Schedule;

// Daily automated backups at 2 AM
Schedule::command('lifna:backup-sites')->dailyAt('02:00')->withoutOverlapping();

// Weekly security update checks (Tuesday 3 AM — avoid Monday morning congestion)
Schedule::command('lifna:security-updates')->weeklyOn(2, '03:00')->withoutOverlapping();

// Daily usage collection at midnight
Schedule::command('lifna:collect-usage')->dailyAt('00:30')->withoutOverlapping();

// Monthly payout calculation — 1st of each month at 6 AM
Schedule::command('lifna:process-payouts')->monthlyOn(1, '06:00')->withoutOverlapping();

// Process pending deletions daily at 4 AM
Schedule::command('lifna:process-deletions')->dailyAt('04:00')->withoutOverlapping();

// Auto-clean actions left running by killed workers (every 5 minutes)
Schedule::command('lifna:sweep-stale-actions --minutes=15')->everyFiveMinutes()->withoutOverlapping();

// Run Drupal cron on every production environment every 15 minutes
Schedule::command('lifna:run-drupal-cron')->everyFifteenMinutes()->withoutOverlapping();
