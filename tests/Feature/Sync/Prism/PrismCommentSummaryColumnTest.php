<?php

namespace Tests\Feature\Sync\Prism;

use App\Sync\Models\Gym;
use App\Sync\Models\PrismProgramComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * #183 S1: `prism_program_comments.summary` is a nullable JSON column the model reads and writes as an array.
 */
class PrismCommentSummaryColumnTest extends TestCase
{
    use RefreshDatabase;

    private function comment(array $attributes = []): PrismProgramComment
    {
        Gym::firstOrCreate(['id' => 'the-cove'], ['name' => 'The Cove']);

        return PrismProgramComment::create(array_merge([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-123',
            'uuid' => '6f1c2d3e-4a5b-4c6d-8e7f-9a0b1c2d3e4f',
            'workout_uuid' => '7d9f2c1e-8a4b-4c3d-9e2f-1a2b3c4d5e6f',
            'body' => 'Too much volume',
        ], $attributes));
    }

    public function test_the_column_exists(): void
    {
        $this->assertTrue(Schema::hasColumn('prism_program_comments', 'summary'));
    }

    public function test_a_comment_without_a_summary_reads_null(): void
    {
        $this->assertNull($this->comment()->fresh()->summary);
    }

    public function test_a_summary_round_trips_as_an_array(): void
    {
        $summary = [
            'reactions' => [['name' => 'Burpees', 'reaction' => 'down']],
            'personalized' => [['from' => 'Back Squat', 'to' => 'Box Squat']],
        ];

        $comment = $this->comment(['summary' => $summary, 'source' => PrismProgramComment::SOURCE_ATHLETE]);

        $this->assertSame($summary, $comment->fresh()->summary);
    }
}
