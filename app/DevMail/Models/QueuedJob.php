<?php

namespace App\DevMail\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A pending job in the database queue's table (#186, O2), read by the local mail outbox only. The outbox never
 * writes, deletes or releases one.
 *
 * @property int $id
 * @property string $queue
 * @property string $payload
 * @property int $attempts
 * @property int|null $reserved_at
 * @property int $available_at
 * @property int $created_at
 */
class QueuedJob extends Model
{
    public $timestamps = false;

    public function getTable(): string
    {
        return (string) config('queue.connections.database.table', 'jobs');
    }

    public function getConnectionName(): ?string
    {
        return config('queue.connections.database.connection');
    }
}
