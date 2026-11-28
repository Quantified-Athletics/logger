<?php

namespace App\ExerciseLibrary;

use RuntimeException;

/**
 * Reads the shared category registry, Logger's byte-equal copy at `database/data/cue/categories.json`.
 * A record's `category` is only one this registry lists.
 */
class CategoryRegistry
{
    public const REGISTRY_PATH = 'database/data/cue/categories.json';

    /**
     * @var list<string>|null
     */
    private ?array $categories = null;

    /**
     * Every category the registry lists, in its order.
     *
     * @return list<string>
     */
    public function categories(): array
    {
        if ($this->categories !== null) {
            return $this->categories;
        }

        $registry = json_decode((string) file_get_contents(base_path(self::REGISTRY_PATH)), true);
        if (! is_array($registry) || ! is_array($registry['categories'] ?? null)) {
            throw new RuntimeException('The category registry at '.self::REGISTRY_PATH.' is unreadable.');
        }

        return $this->categories = array_values(array_map('strval', $registry['categories']));
    }

    public function contains(?string $category): bool
    {
        return $category !== null && in_array($category, $this->categories(), true);
    }
}
