<?php

declare(strict_types=1);

namespace App\Domain\Notification\Services;

use App\Domain\Authentication\Models\User;
use App\Domain\Notification\Models\UserNewItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The AO's NEW badge (business decision, 2026-12-16), on the notification bell
 * and on the dashboard: a Pre-DPC received, a DPC returned to the AO.
 *
 * Kept apart from a notification's `read_at` on purpose: opening the notification
 * list, or the bell, marks nothing seen. Only the user opening the proposal's own
 * detail page does — for that user alone, every other AO keeping theirs. Each
 * send is its own row (`revision_key`), so a resend is NEW again.
 */
class NewItemTracker
{
    public function flag(int $userId, Model $subject, string $event, string $revisionKey, string $label, string $url): void
    {
        UserNewItem::query()->firstOrCreate(
            [
                'user_id' => $userId,
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => (int) $subject->getKey(),
                'event' => $event,
                'revision_key' => $revisionKey,
            ],
            ['label' => mb_substr($label, 0, 255), 'url' => mb_substr($url, 0, 512)],
        );
    }

    /** The user has opened the proposal's detail page: nothing on it is new to them now. */
    public function markSeen(?User $user, Model $subject): void
    {
        if ($user === null) {
            return;
        }

        UserNewItem::query()
            ->where('user_id', $user->id)
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', (int) $subject->getKey())
            ->unseen()
            ->update(['seen_at' => now()]);
    }

    /**
     * What is new to the user, newest first.
     *
     * @return Collection<int, UserNewItem>
     */
    public function unseen(User $user, int $limit = 10): Collection
    {
        return UserNewItem::query()->where('user_id', $user->id)->unseen()
            ->orderByDesc('id')->limit($limit)->get();
    }

    public function isNew(?User $user, Model $subject): bool
    {
        return $user !== null && UserNewItem::query()
            ->where('user_id', $user->id)
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', (int) $subject->getKey())
            ->unseen()
            ->exists();
    }
}
