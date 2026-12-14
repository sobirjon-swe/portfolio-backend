<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Message;
use App\Repositories\Contracts\MessageRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class MessageService
{
    /**
     * Rows per page when the caller does not ask for a specific size.
     */
    public const DEFAULT_PER_PAGE = 20;

    /**
     * Upper bound so a crafted ?per_page= cannot pull the whole table.
     */
    public const MAX_PER_PAGE = 100;

    public function __construct(
        private readonly MessageRepositoryInterface $repository,
        private readonly TelegramNotifier $telegram,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Message>
     */
    public function list(?int $perPage = null): LengthAwarePaginator
    {
        $perPage = max(1, min($perPage ?? self::DEFAULT_PER_PAGE, self::MAX_PER_PAGE));

        return $this->repository->paginate($perPage);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Message
    {
        // Telegram-only inquiries have no email. Keep the existing non-null
        // string column and leave that channel out of the notification.
        $data['email'] ??= '';
        $data += ['telegram' => null, 'phone' => null, 'budget' => null];
        $payload = $data;
        unset($payload['idempotency_key']);
        if (isset($data['idempotency_key'])) {
            $data['idempotency_key'] = strtolower($data['idempotency_key']);
        }

        $configured = $this->telegram->isConfigured();
        $message = $this->repository->create($data + [
            'telegram_delivery' => $configured ? 'pending' : 'not_configured',
        ]);

        if (! $message->wasRecentlyCreated) {
            if ($message->only(array_keys($payload)) !== $payload) {
                throw new ConflictHttpException('This idempotency key is already used for another message.');
            }

            return $message;
        }

        if (! $configured) {
            return $message;
        }

        // Contact metadata and labels fit within 850 Unicode characters. Limit the
        // preview so the whole alert stays below Telegram's 4096 UTF-16 units.
        $preview = mb_strlen($message->body, 'UTF-8') > 1000
            ? rtrim(mb_substr($message->body, 0, 1000, 'UTF-8')).'…'
            : $message->body;
        $sent = $this->telegram->notify('📬 Yangi xabar #'.$message->id, [
            'Ism' => $message->name,
            'Email' => $message->email,
            'Telegram' => (string) ($message->telegram ?? ''),
            'Telefon' => (string) ($message->phone ?? ''),
            'Budjet' => (string) ($message->budget ?? ''),
        ], $preview);

        try {
            $message->update(['telegram_delivery' => $sent ? 'sent' : 'failed']);
        } catch (QueryException $exception) {
            Log::warning('Unable to record Telegram delivery', [
                'message_id' => $message->id,
                'exception_type' => $exception::class,
            ]);
        }

        return $message;
    }

    public function delete(int $id): void
    {
        $message = $this->repository->findById($id);

        if ($message === null) {
            throw (new ModelNotFoundException)->setModel(Message::class, [$id]);
        }

        $this->repository->delete($message);
    }
}
