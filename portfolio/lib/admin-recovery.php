<?php
declare(strict_types=1);

require_once __DIR__ . '/admin-account.php';

use App\Models\User;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;

function adminRecoveryMailer(): ?string
{
    $name = (string) config('portfolio.recovery_mailer');
    $mailers = config('mail.mailers');
    $transport = $mailers[$name]['transport'] ?? '';
    if ($transport === 'array' && app()->environment('testing')) {
        return $name;
    }
    // A log or failover-to-log mailer could expose a recovery link in logs.
    return in_array($transport, ['smtp', 'sendmail', 'ses', 'postmark', 'resend'], true) ? $name : null;
}

function adminRecoveryRate(string $operation, int $limit, int $window): void
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $key = 'portfolio-recovery:' . $operation . ':' . hash('sha256', $ip);
    $lock = adminLock(dataDir('admin') . '/recovery-rate');
    if (RateLimiter::tooManyAttempts($key, $limit)) {
        header('Retry-After: ' . max(1, RateLimiter::availableIn($key)));
        reject(429, 'rate');
    }
    RateLimiter::hit($key, $window);
    fclose($lock);
}

function adminRequestReset(array $body): never
{
    $mailer = adminRecoveryMailer();
    if ($mailer === null) {
        reject(503, 'recovery_unavailable');
    }
    $email = strtolower(trim(adminField($body['email'] ?? '')));
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        reject(422, 'invalid');
    }
    adminRecoveryRate('request', 5, 900);
    $response = ['ok' => true];
    // Finish the same response for every email before performing mail delivery
    // in production, so SMTP delays cannot reveal which account exists.
    $finished = function_exists('fastcgi_finish_request');
    if ($finished) {
        ignore_user_abort(true);
        session_write_close();
        echo json_encode($response, JSON_THROW_ON_ERROR);
        fastcgi_finish_request();
    }
    try {
        adminSendReset($email, $mailer);
    } catch (Throwable) {
        error_log('Portfolio admin recovery email could not be delivered.');
    }
    if ($finished) {
        exit;
    }
    reply(200, $response);
}

function adminSendReset(string $email, string $mailer): void
{
    $lock = adminLock(dataDir('admin') . '/account');
    $owner = adminRemoteConfig();
    if (!hash_equals($owner['email'], $email)) {
        fclose($lock);
        return;
    }
    $user = User::query()->findOrFail($owner['id']);
    $broker = Password::broker();
    if ($broker->getRepository()->recentlyCreatedToken($user)) {
        fclose($lock);
        return;
    }
    $url = preview()
        ? 'http://' . $_SERVER['HTTP_HOST'] . '/admin'
        : (string) config('portfolio.admin_url');
    $token = $broker->createToken($user);
    fclose($lock);
    $link = $url . '#reset=' . rawurlencode($token);
    Mail::mailer($mailer)->raw(
        "Portfolio admin parolini yangilash uchun ushbu havolani oching:\n\n{$link}\n\n"
        . 'Havola 30 daqiqa amal qiladi va bir marta ishlatiladi. '
        . 'Agar so‘rovni siz yubormagan bo‘lsangiz, bu xatni e’tiborsiz qoldiring.',
        static function (Message $message) use ($user): void {
            $message->to($user->getEmailForPasswordReset())->subject('Portfolio admin parolini tiklash');
        }
    );
}

function adminResetPassword(array $body): never
{
    adminRecoveryRate('reset', 8, 900);
    $token = adminField($body['token'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
        reject(422, 'recovery_link');
    }
    $password = adminNewPassword($body);
    $lock = adminLock(dataDir('admin') . '/account');
    $owner = ['mode' => 'laravel'] + adminRemoteConfig();
    $user = User::query()->findOrFail($owner['id']);
    if (!Password::broker()->tokenExists($user, $token)) {
        reject(422, 'recovery_link');
    }
    DB::transaction(static function () use ($user, $password): void {
        $user->password = Hash::make($password);
        adminInvalidateCredentials($user);
    });
    fclose($lock);
    adminRotate();
    adminSessionData($owner);
}
