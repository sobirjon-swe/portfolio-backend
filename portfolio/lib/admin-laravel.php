<?php
declare(strict_types=1);

require_once __DIR__ . '/kernel.php';

function adminOwnerBindingPath(): string
{
    $base = function_exists('portfolioData') ? portfolioData() : storage_path('portfolio');
    return $base . '/admin/owner-binding.json';
}

function adminRemoteConfig(): array
{
    portfolioKernel();
    $configured = trim((string) config('portfolio.admin_email'));
    $users = \App\Models\User::query()->select(['id', 'email']);
    if ($configured !== '') {
        $file = adminOwnerBindingPath();
        $binding = is_file($file) ? json_decode(file_get_contents($file), true, 8, JSON_THROW_ON_ERROR) : null;
        if (($binding['configuredEmail'] ?? null) === $configured) {
            $id = $binding['id'] ?? null;
            if (!is_string($id) || !preg_match('/^[1-9][0-9]*$/D', $id)) {
                reject(503, 'unavailable');
            }
            $users->whereKey($id);
        } else {
            // An operator can still choose a different owner in configuration.
            $users->where('email', $configured);
        }
    }
    $matches = $users->limit(2)->get();
    if ($matches->count() !== 1) {
        reject(503, 'unavailable');
    }
    $account = $matches->first();
    $email = strtolower(trim((string) $account->email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)
        || (app()->environment('production') && $email === 'test@example.com')) {
        reject(503, 'unavailable');
    }
    return [
        'source' => hash('sha256', $account->getKey() . '|' . $email),
        'email' => $email,
        'id' => (string) $account->getKey(),
    ];
}

function adminRemoteLogout(array $config, string $token): void
{
    // A network outage must not stop the local cookie/session from being invalidated.
    portfolioCall('/logout', $token, []);
}

function adminRemoteMe(array $config, string $token): ?string
{
    [$code, $data] = portfolioCall('/me', $token);
    if (in_array($code, [401, 403], true)) {
        return null;
    }
    if ($code !== 200 || !is_array($data['data'] ?? null)) {
        $code === 429 ? reject(429, 'rate') : reject(503, 'unavailable');
    }
    $identity = $data['data'];
    $id = $identity['id'] ?? null;
    if ((!is_string($id) && !is_int($id)) || (string) $id !== $config['id']
        || strtolower(adminField($identity['email'] ?? '')) !== $config['email']) {
        return null;
    }
    // Current UserResource has no role field, so the configured owner is mandatory.
    if (isset($identity['role']) && !in_array($identity['role'], ['admin', 'owner'], true)) {
        return null;
    }
    return (string) $id;
}

function adminRemoteLogin(array $config, string $email, string $password): array
{
    if ($email !== $config['email'] || $password === '') {
        reject(401, 'credentials');
    }
    [$code, $result] = portfolioCall('/login', '', [
        'email' => $email, 'password' => $password, 'device_name' => 'Portfolio admin',
    ]);
    if (in_array($code, [401, 403, 422], true)) {
        reject(401, 'credentials');
    }
    $token = adminField($result['data']['token'] ?? '');
    if ($code !== 200 || $token === '') {
        $code === 429 ? reject(429, 'rate') : reject(503, 'unavailable');
    }
    $id = adminRemoteMe($config, $token);
    if ($id === null) {
        adminRemoteLogout($config, $token);
        reject(403, 'forbidden');
    }
    return ['mode' => 'laravel', 'source' => $config['source'], 'email' => $email, 'id' => $id, 'token' => $token];
}

function adminRemoteInbox(array $config): array
{
    $inbox = [];
    $page = 1;
    do {
        [$code, $result] = portfolioCall(
            '/messages?per_page=100&page=' . $page, $_SESSION['owner']['token']
        );
        if ($code !== 200 || !is_array($result['data'] ?? null)) {
            if (in_array($code, [401, 403], true)) {
                adminRotate();
                reject(401, 'unauthorized');
            }
            $code === 429 ? reject(429, 'rate') : reject(503, 'unavailable');
        }
        foreach ($result['data'] as $item) {
            if (!is_array($item) || !is_numeric($item['id'] ?? null)) {
                continue;
            }
            $body = adminField($item['body'] ?? '');
            $intent = 'project';
            $lang = 'uz';
            $deadline = $document = '';
            if (preg_match('/^\[(Loyiha|Vakansiya) · (UZ|EN|RU)\]\s*/u', $body, $header)) {
                $intent = $header[1] === 'Vakansiya' ? 'vacancy' : 'project';
                $lang = strtolower($header[2]);
                $body = substr($body, strlen($header[0]));
                // Unpack optional fields added by messageFields() in lib/laravel.php.
                if (preg_match('~\n\nHujjat: (https://[^\s]{1,1000})\z~iu', $body, $suffix)
                    && filter_var($suffix[1], FILTER_VALIDATE_URL) && parse_url($suffix[1], PHP_URL_USER) === null) {
                    $document = $suffix[1];
                    $body = substr($body, 0, -strlen($suffix[0]));
                }
                if (preg_match('/\n\nMuddat: ([^\r\n]{1,120})\z/u', $body, $suffix)) {
                    $deadline = $suffix[1];
                    $body = substr($body, 0, -strlen($suffix[0]));
                }
            }
            $contact = adminField($item['email'] ?? '') ?: (adminField($item['telegram'] ?? '') ?: adminField($item['phone'] ?? ''));
            $id = 'laravel-' . (int) $item['id'];
            $inbox[$id] = [
                'id' => $id, 'date' => adminField($item['created_at'] ?? ''), 'intent' => $intent,
                'name' => adminField($item['name'] ?? ''), 'contact' => $contact, 'message' => $body,
                'budget' => adminField($item['budget'] ?? ''), 'deadline' => $deadline, 'document' => $document,
                'lang' => $lang, 'status' => !empty($item['is_read']) ? 'read' : 'new',
                'telegramDelivery' => $item['telegram_delivery'] ?? null,
            ];
        }
        // Laravel's paginator supplies the page count. Never follow arbitrary next URLs.
        $last = (int) ($result['meta']['last_page'] ?? 1);
        if (($last > 1 && (int) ($result['meta']['current_page'] ?? $page) !== $page) || $last > 10000) {
            reject(503, 'unavailable');
        }
        $page++;
    } while ($page <= $last);
    return $inbox;
}
