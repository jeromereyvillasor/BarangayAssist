<?php

namespace Tests\Feature\Ai;

use App\Services\Ai\ClassificationInput;
use App\Services\Ai\ClassificationResult;
use App\Services\Ai\ClassifierResponseValidator;
use App\Services\Ai\Contracts\ConcernClassifier;
use App\Services\Ai\DescriptionSanitizer;
use App\Services\Ai\FakeClassifier;
use App\Services\Ai\TransientClassifierException;
use App\Services\Ai\UnconfiguredClassifier;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The provider-independent AI parts: sanitizer, response validator,
 * classifier binding, and the test-only fake. No network access.
 */
class ClassifierComponentsTest extends TestCase
{
    private const ALLOWED = [1, 2, 3];

    // ---------------------------------------------------------------- sanitizer

    /** @return array<string, array{string, string}> */
    public static function personalDetails(): array
    {
        return [
            'email' => ['Contact me at maria.santos@example.test please', 'Contact me at [email removed] please'],
            'mobile, local format' => ['Call 09171234567 anytime', 'Call [phone removed] anytime'],
            'mobile, spaced' => ['Call 0917 123 4567 anytime', 'Call [phone removed] anytime'],
            'mobile, international' => ['Call +63 917 123 4567 anytime', 'Call [phone removed] anytime'],
            'mobile, dashed' => ['Call +63-917-123-4567.', 'Call [phone removed].'],
            'landline with area code' => ['Hall: (043) 288 1234', 'Hall: [phone removed]'],
            'local landline' => ['Hall: 288-1234', 'Hall: [phone removed]'],
        ];
    }

    #[DataProvider('personalDetails')]
    public function test_sanitizer_removes_contact_details(string $input, string $expected): void
    {
        $this->assertSame($expected, (new DescriptionSanitizer)->sanitize($input));
    }

    public function test_sanitizer_keeps_ordinary_numbers(): void
    {
        $text = 'Since 2026-11-04 the drain on Blk 12 Lot 5 has overflowed for 3 nights; repairs cost 1,500 pesos.';

        $this->assertSame($text, (new DescriptionSanitizer)->sanitize($text));
    }

    public function test_sanitizer_limits_length(): void
    {
        config(['barangayassist.ai.max_input_chars' => 20]);

        $this->assertSame('Flooding near the ri', (new DescriptionSanitizer)->sanitize('  Flooding near the river bank.  '));
    }

    // ---------------------------------------------------------------- validator

    public function test_valid_answer_is_accepted(): void
    {
        $result = (new ClassifierResponseValidator)->validate(['category_id' => 2, 'confidence' => 0.84, 'reason' => "  Mentions a   broken\nstreetlight. "], self::ALLOWED);

        $this->assertSame(ClassificationResult::COMPLETED, $result->status);
        $this->assertSame(2, $result->categoryId);
        $this->assertSame(0.84, $result->confidence);
        $this->assertSame('Mentions a broken streetlight.', $result->reason);
        $this->assertNull($result->errorCode);
    }

    public function test_json_text_and_no_matching_category_are_accepted(): void
    {
        $result = (new ClassifierResponseValidator)->validate('{"category_id": null, "confidence": 0.3, "reason": "Unclear."}', self::ALLOWED);

        $this->assertSame(ClassificationResult::COMPLETED, $result->status);
        $this->assertNull($result->categoryId);
        $this->assertSame(0.3, $result->confidence);
    }

    public function test_confidence_and_reason_are_optional(): void
    {
        $result = (new ClassifierResponseValidator)->validate(['category_id' => 1], self::ALLOWED);

        $this->assertSame(ClassificationResult::COMPLETED, $result->status);
        $this->assertNull($result->confidence);
        $this->assertNull($result->reason);
    }

    public function test_long_reason_is_shortened(): void
    {
        $result = (new ClassifierResponseValidator)->validate(['category_id' => 1, 'reason' => str_repeat('a', 400)], self::ALLOWED);

        $this->assertSame(ClassifierResponseValidator::REASON_MAX_LENGTH, mb_strlen($result->reason));
    }

    /** @return array<string, array{mixed, string}> */
    public static function rejectedAnswers(): array
    {
        return [
            'not JSON' => ['category: 2', 'invalid_json'],
            'JSON list' => ['[2]', 'schema_invalid'],
            'number' => [2, 'schema_invalid'],
            'missing category_id' => [['confidence' => 0.9], 'schema_invalid'],
            'category_id as text' => [['category_id' => '2'], 'schema_invalid'],
            'category_id as float' => [['category_id' => 2.0], 'schema_invalid'],
            'category_id as boolean' => [['category_id' => true], 'schema_invalid'],
            'confidence above 1' => [['category_id' => 2, 'confidence' => 1.5], 'schema_invalid'],
            'negative confidence' => [['category_id' => 2, 'confidence' => -0.1], 'schema_invalid'],
            'confidence as text' => [['category_id' => 2, 'confidence' => 'high'], 'schema_invalid'],
            'reason not text' => [['category_id' => 2, 'reason' => ['a']], 'schema_invalid'],
            'invented category' => [['category_id' => 99, 'confidence' => 0.99], 'category_not_allowed'],
        ];
    }

    #[DataProvider('rejectedAnswers')]
    public function test_invalid_answers_are_rejected(mixed $payload, string $code): void
    {
        $result = (new ClassifierResponseValidator)->validate($payload, self::ALLOWED);

        $this->assertSame(ClassificationResult::INVALID, $result->status);
        $this->assertSame($code, $result->errorCode);
        $this->assertNull($result->categoryId);
        $this->assertNull($result->reason);
    }

    // ---------------------------------------------------------------- binding

    public function test_no_provider_means_not_configured(): void
    {
        $classifier = app(ConcernClassifier::class);

        $this->assertInstanceOf(UnconfiguredClassifier::class, $classifier);
        $this->assertFalse($classifier->isAvailable());
        $result = $classifier->classify(new ClassificationInput('Flooded road', []));
        $this->assertSame(ClassificationResult::FAILED, $result->status);
        $this->assertSame('not_configured', $result->errorCode);
    }

    public function test_fake_provider_is_bound_only_in_the_testing_environment(): void
    {
        config(['barangayassist.ai.provider' => 'fake']);
        $this->app->forgetInstance(ConcernClassifier::class);
        $this->assertInstanceOf(FakeClassifier::class, app(ConcernClassifier::class));

        foreach (['local', 'production'] as $environment) {
            $this->app['env'] = $environment;
            $this->app->forgetInstance(ConcernClassifier::class);
            $this->assertInstanceOf(UnconfiguredClassifier::class, app(ConcernClassifier::class), $environment);
        }
        $this->app['env'] = 'testing';
    }

    public function test_unknown_provider_names_are_not_configured(): void
    {
        config(['barangayassist.ai.provider' => 'some-provider']);
        $this->app->forgetInstance(ConcernClassifier::class);

        $this->assertInstanceOf(UnconfiguredClassifier::class, app(ConcernClassifier::class));
    }

    // ---------------------------------------------------------------- fake

    public function test_fake_default_answer_uses_category_names(): void
    {
        $fake = new FakeClassifier(new ClassifierResponseValidator);
        $categories = [
            ['category_id' => 1, 'category_name' => 'Infrastructure', 'description' => null],
            ['category_id' => 2, 'category_name' => 'Sanitation', 'description' => null],
        ];

        $match = $fake->classify(new ClassificationInput('A sanitation problem near the market.', $categories));
        $none = $fake->classify(new ClassificationInput('Loud karaoke at night.', $categories));

        $this->assertSame(2, $match->categoryId);
        $this->assertSame(ClassificationResult::COMPLETED, $none->status);
        $this->assertNull($none->categoryId);
        $this->assertCount(2, $fake->received);
    }

    public function test_fake_queued_answers_are_validated_and_exceptions_thrown(): void
    {
        $fake = (new FakeClassifier(new ClassifierResponseValidator))
            ->respondWith(['category_id' => 42], new TransientClassifierException('timeout'));
        $input = new ClassificationInput('Flooding', [['category_id' => 1, 'category_name' => 'Environment', 'description' => null]]);

        $this->assertSame('category_not_allowed', $fake->classify($input)->errorCode);

        $this->expectException(TransientClassifierException::class);
        $fake->classify($input);
    }

    // ---------------------------------------------------------------- network guard

    public function test_outgoing_http_requests_are_blocked_in_tests(): void
    {
        $this->expectException(RuntimeException::class);

        Http::get('https://ai-provider.invalid/v1/classify');
    }
}
