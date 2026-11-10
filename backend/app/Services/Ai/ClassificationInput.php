<?php

namespace App\Services\Ai;

/**
 * Everything a classifier may see (D8): the sanitized description and the
 * active category choices. Names, contact details, reference numbers,
 * location, barangay, and photos are never part of it.
 */
final readonly class ClassificationInput
{
    /**
     * @param  list<array{category_id: int, category_name: string, description: ?string}>  $categories
     */
    public function __construct(
        public string $description,
        public array $categories,
    ) {}

    /** @return list<int> */
    public function categoryIds(): array
    {
        return array_map(fn (array $category) => $category['category_id'], $this->categories);
    }
}
