<?php
declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;

function adminNewPassword(array $body): string
{
    $password = adminField($body['password'] ?? '');
    if (strlen($password) > 72 || mb_strlen($password, 'UTF-8') < 12
        || preg_match('/[\x00-\x1f\x7f]/', $password)) {
        reject(422, 'account_password');
    }
    if (!hash_equals($password, adminField($body['confirmation'] ?? ''))) {
        reject(422, 'account_confirmation');
    }
    return $password;
}

function adminInvalidateCredentials(User $user): void
{
    Password::broker()->deleteToken($user);
    $user->setRememberToken(null);
    $user->saveOrFail();
    $user->tokens()->delete();
}

function adminChangeAccount(array $owner, array $body): never
{
    $change = adminField($body['change'] ?? '');
    $current = adminField($body['currentPassword'] ?? '');
    if ($current === '' || strlen($current) > 512 || str_contains($current, "\0")) {
        reject(422, 'current_password');
    }

    $email = null;
    $password = null;
    switch ($change) {
        case 'email':
            $email = strtolower(trim(adminField($body['email'] ?? '')));
            if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
                || (app()->environment('production') && $email === 'test@example.com')) {
                reject(422, 'account_email');
            }
            break;
        case 'password':
            $password = adminNewPassword($body);
            break;
        default:
            reject(422, 'invalid');
    }

    $lock = adminLock(dataDir('admin') . '/account');
    $key = 'portfolio-account:' . hash('sha256', $owner['id']);
    if (RateLimiter::tooManyAttempts($key, ADMIN_LOGIN_LIMIT)) {
        header('Retry-After: ' . max(1, RateLimiter::availableIn($key)));
        reject(429, 'rate');
    }
    if (adminRemoteConfig()['source'] !== $owner['source']) {
        reject(401, 'unauthorized');
    }
    // Recheck token ownership after acquiring the lock. Another browser could
    // have changed credentials and invalidated this session while we waited.
    $token = $_SESSION['owner']['token'];
    if (adminRemoteMe($owner, $token) !== $owner['id']) {
        adminRotate();
        reject(401, 'unauthorized');
    }
    $user = User::query()->findOrFail($owner['id']);
    if (!Hash::check($current, $user->getAuthPassword())) {
        RateLimiter::hit($key, ADMIN_LOGIN_WINDOW);
        reject(422, 'current_password');
    }
    if ($email !== null && $email === $owner['email']) {
        reject(422, 'account_unchanged_email');
    }
    if ($password !== null && hash_equals($current, $password)) {
        reject(422, 'account_unchanged_password');
    }

    try {
        DB::transaction(function () use ($user, $email, $password): void {
            if ($email !== null) {
                if (User::query()->whereRaw('LOWER(email) = ?', [$email])
                    ->whereKeyNot($user->getKey())->exists()) {
                    reject(409, 'account_email_exists');
                }
                $configured = trim((string) config('portfolio.admin_email'));
                if ($configured !== '') {
                    // Pin the already authenticated owner before changing the
                    // selector email. A failed DB write leaves the same owner.
                    saveJson(adminOwnerBindingPath(), [
                        'configuredEmail' => $configured,
                        'id' => (string) $user->getKey(),
                    ]);
                }
                Password::broker()->deleteToken($user);
                $user->email = $email;
                $user->email_verified_at = null;
            }
            if ($password !== null) {
                $user->password = Hash::make($password);
            }
            adminInvalidateCredentials($user);
        });
    } catch (UniqueConstraintViolationException) {
        reject(409, 'account_email_exists');
    }
    RateLimiter::clear($key);
    fclose($lock);
    adminRotate();
    adminSessionData($owner);
}
