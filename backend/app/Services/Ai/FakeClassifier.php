<?php

namespace App\Services\Ai;

use App\Services\Ai\Contracts\ConcernClassifier;
use Throwable;

/**
 * Test-only classifier. It is bound only when APP_ENV=testing and
 * AI_PROVIDER=fake, so its suggestions can never reach the live database.
 * It makes no network calls.
 *
 * Queued answers (raw payloads or exceptions) are used first, in order, and
 * go through ClassifierResponseValidator like a real provider's would.
 * Without queued answers it picks the first category whose name appears in
 * the description, or returns "no category" with low confidence.
 */
class FakeClassifier implements ConcernClassifier
{
    public const PROVIDER = 'fake';

    public const MODEL = 'fake-classifier';

    /** @var list<mixed> */
    private array $queued = [];

    /** @var list<ClassificationInput> */
    public array $received = [];

    public function __construct(private readonly ClassifierResponseValidator $validator) {}

    /** Queue raw answers (arrays, JSON strings, or exceptions to throw). */
    public function respondWith(mixed ...$responses): static
    {
        array_push($this->queued, ...$responses);

        return $this;
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function provider(): ?string
    {
        return self::PROVIDER;
    }

    public function model(): ?string
    {
        return self::MODEL;
    }

    public function classify(ClassificationInput $input): ClassificationResult
    {
        $this->received[] = $input;

        $response = $this->queued === [] ? $this->defaultAnswer($input) : array_shift($this->queued);
        if ($response instanceof Throwable) {
            throw $response;
        }

        return $this->validator->validate($response, $input->categoryIds());
    }

    /** @return array{category_id: ?int, confidence: float, reason: string} */
    private function defaultAnswer(ClassificationInput $input): array
    {
        foreach ($input->categories as $category) {
            if (mb_stripos($input->description, $category['category_name']) !== false) {
                return [
                    'category_id' => $category['category_id'],
                    'confidence' => 0.9,
                    'reason' => "The description mentions {$category['category_name']}.",
                ];
            }
        }

        return ['category_id' => null, 'confidence' => 0.2, 'reason' => 'No listed category clearly matches the description.'];
    }
}
