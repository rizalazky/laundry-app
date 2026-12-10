# Deployment Guide

## Laravel Scheduler (Cron)

The application uses Laravel's scheduler for recurring maintenance tasks, subscription lifecycle transitions, invoice processing, and reminders.

### Configure the server cron

Configure **one cron entry** on every environment where scheduled tasks must run (for example, staging and production).

In cPanel, open **Cron Jobs** and add this command with a frequency of **once every minute**:

```cron
* * * * * cd /home/USERNAME/laundry-app && php artisan schedule:run >> /dev/null 2>&1
```

Replace `USERNAME` with the server account username and adjust the project path to the directory containing the application's `artisan` file.

If the server does not resolve the correct PHP CLI binary from `php`, use the absolute path to the PHP executable configured for the site's PHP version. The cron command must run from the Laravel project directory.

> Do not create a separate server cron entry for every scheduled Artisan command. The single `schedule:run` entry asks Laravel to run whichever scheduled tasks are due.

### Scheduled application tasks

The schedules are defined in `routes/console.php`.

| Artisan command | Frequency | Purpose |
| --- | --- | --- |
| `loyalty:expire-points` | Every minute | Expire loyalty points that have reached their expiry. |
| `mass-invoices:run-due` | Every minute | Process mass-invoice schedules that are due. |
| `subscriptions:activate-paid-invoices` | Every minute | Activate subscriptions associated with paid invoices. |
| `subscriptions:sync-lifecycle` | Every minute | Synchronize subscription lifecycle states, including trial and paid-period expiry transitions. |
| `subscriptions:expire-invoices` | Every minute | Expire subscription invoices that have passed their payment deadline. |
| `subscriptions:reconcile-pending-payments` | Every five minutes | Reconcile subscription payments that are still pending. |
| `subscriptions:send-renewal-reminders` | Daily at 09:00 | Send subscription renewal reminders. |

The scheduled tasks use `withoutOverlapping()` to avoid starting another run while a previous execution is still holding its scheduler lock.

### Verify the scheduler

Run these commands from the application directory.

List the registered schedules:

```bash
php artisan schedule:list
```

This confirms that Laravel has registered the tasks and displays their next due times. It does **not** prove that the server cron is invoking the scheduler.

Run the scheduler once manually:

```bash
php artisan schedule:run
```

For a focused subscription lifecycle check, run the command directly:

```bash
php artisan subscriptions:sync-lifecycle -v
```

Then verify the affected subscription in the Admin SaaS **Subscription Tenants** page or in the database.

### Troubleshooting

If a subscription remains `Trialing` after its `trial_ends_at` timestamp:

1. Confirm the server cron entry exists, is enabled, and points to the correct Laravel project directory.
2. Confirm the cron uses the intended PHP CLI version.
3. Run `php artisan schedule:list` to check that `subscriptions:sync-lifecycle` is registered.
4. Run `php artisan subscriptions:sync-lifecycle -v` manually and inspect its output.
5. Check the application and server cron logs for errors.

A task appearing in `schedule:list` only means it is registered. The external cron entry is what invokes Laravel's scheduler every minute.
