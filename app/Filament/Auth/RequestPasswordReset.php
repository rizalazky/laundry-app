<?php

namespace App\Filament\Auth;

use App\Models\User;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BaseRequestPasswordReset;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Password;
use LogicException;
use SensitiveParameter;

/**
 * Filament's built-in request page, adjusted for this app:
 *
 * - Email reset is only for tenant owners and super admins; employees ask
 *   the owner to change their password. Access is checked with
 *   PasswordResetAccess instead of panel access because owners start from
 *   the shared login page.
 * - The response is always the same generic message, whether or not the
 *   email is registered, so the form cannot be used to enumerate accounts.
 * - Labels are Bahasa Indonesia, matching the rest of the UI.
 *
 * Everything else (broker, token, notification, rate limiting) is the
 * stock Filament/Laravel password reset flow.
 */
class RequestPasswordReset extends BaseRequestPasswordReset
{
    public function request(): void
    {
        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return;
        }

        $data = $this->form->getState();

        // Only owners and super admins receive a reset email (and token).
        // Everyone else gets the same generic response, so the form does
        // not reveal whether an email is registered or which role it has.
        $user = User::query()->where('email', $data['email'] ?? null)->first();

        if (! $user instanceof User || ! PasswordResetAccess::allows($user, Filament::getCurrentOrDefaultPanel())) {
            $this->getSentNotification(Password::RESET_LINK_SENT)?->send();

            $this->form->fill();

            return;
        }

        Password::broker(Filament::getAuthPasswordBroker())->sendResetLink(
            $this->getCredentialsFromFormData($data),
            function (CanResetPassword $user, #[SensitiveParameter] string $token): void {
                if (! PasswordResetAccess::allows($user, Filament::getCurrentOrDefaultPanel())) {
                    return;
                }

                if (! method_exists($user, 'notify')) {
                    $userClass = $user::class;

                    throw new LogicException("Model [{$userClass}] does not have a [notify()] method.");
                }

                $notification = app(ResetPasswordNotification::class, ['token' => $token]);
                $notification->url = Filament::getResetPasswordUrl($token, $user);

                $user->notify($notification);

                if (class_exists(PasswordResetLinkSent::class)) {
                    event(new PasswordResetLinkSent($user));
                }
            },
        );

        $this->getSentNotification(Password::RESET_LINK_SENT)?->send();

        $this->form->fill();
    }

    protected function getSentNotification(string $status): ?Notification
    {
        return Notification::make()
            ->title('Periksa email Anda')
            ->body('Jika email terdaftar, tautan untuk mengatur ulang kata sandi telah dikirim. Tautan berlaku selama 60 menit.')
            ->success();
    }

    protected function getFailureNotification(string $status): ?Notification
    {
        return $this->getSentNotification($status);
    }

    protected function getRateLimitedNotification(TooManyRequestsException $exception): ?Notification
    {
        return Notification::make()
            ->title('Terlalu banyak permintaan')
            ->body("Silakan coba lagi dalam {$exception->secondsUntilAvailable} detik.")
            ->danger();
    }

    public function getSubheading(): string|Htmlable|null
    {
        if (Filament::getCurrentOrDefaultPanel()->getId() === 'admin') {
            return null;
        }

        return 'Pemilik usaha dapat mengatur ulang kata sandi melalui email. Karyawan, silakan hubungi pemilik usaha untuk mengubah kata sandi Anda.';
    }

    protected function getEmailFormComponent(): Component
    {
        return parent::getEmailFormComponent()
            ->label('Alamat email');
    }

    public function loginAction(): Action
    {
        return Action::make('login')
            ->link()
            ->label('Kembali ke halaman masuk')
            ->icon(Heroicon::ArrowLeft)
            ->url(filament()->getLoginUrl());
    }

    public function getTitle(): string|Htmlable
    {
        return 'Atur ulang kata sandi';
    }

    public function getHeading(): string|Htmlable|null
    {
        return 'Lupa kata sandi?';
    }

    protected function getRequestFormAction(): Action
    {
        return Action::make('request')
            ->label('Kirim tautan atur ulang')
            ->submit('request');
    }
}
