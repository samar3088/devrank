<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Older notifications do not record who they are about, so a deleted person's
     * name could never be found again. The name at the start becomes "A candidate".
     */
    public function up(): void
    {
        foreach ([
            ['new_application', 'body', ' applied to '],
            ['hire_verified', 'body', ' confirmed their hire for '],
            ['hire_declined', 'body', ' indicated the hire for '],
            ['interest_response', 'title', ' accepted your interest'],
            ['interest_response', 'title', ' declined your interest'],
            ['new_reply', 'title', ' answered your question'],
        ] as [$type, $column, $phrase]) {
            DB::update(
                "UPDATE user_notifications SET {$column} = CONCAT('A candidate', SUBSTRING({$column}, LOCATE(?, {$column})))
                 WHERE type = ? AND actor_id IS NULL AND LOCATE(?, {$column}) > 0",
                [$phrase, $type, $phrase]
            );
        }
    }

    /** The names are gone on purpose. */
    public function down(): void {}
};
