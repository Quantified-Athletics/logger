<?php

namespace Tests\Feature\PR;

/**
 * For tests of the tools that clean up live PR rows sharing a natural key, which run on a database the
 * unique index (#120 S2) has not yet reached: rolls the index migration back so the test can seed them.
 */
trait WithoutPrNaturalKeyIndex
{
    private function dropPrNaturalKeyIndex(): void
    {
        (require base_path('database/migrations/2026_12_01_190000_add_pr_natural_key_unique_index_to_personal_records_table.php'))->down();
    }
}
