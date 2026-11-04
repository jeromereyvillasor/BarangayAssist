<?php

namespace App\Http\Requests\Concerns;

use App\Support\PhoneNumber;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Public citizen concern submission (research Fig. 3.6): submitter and
 * contact information, barangay, specific location, description, and an
 * optional supporting photo. Category is NOT collected from residents;
 * it is decided through AI-assisted review by authorized personnel.
 */
class StoreConcernRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $uploads = config('barangayassist.uploads');

        return [
            'barangay_id' => ['required', 'integer', Rule::exists('barangays', 'barangay_id')->where('status', 'active')],
            'submitter_name' => ['required', 'string', 'min:2', 'max:150'],
            'contact_number' => ['required', 'string', 'max:20', function (string $attribute, mixed $value, Closure $fail) {
                if (PhoneNumber::normalize(is_string($value) ? $value : null) === null) {
                    $fail('Enter a valid Philippine mobile number, for example 0917 123 4567.');
                }
            }],
            'contact_email' => ['nullable', 'string', 'email', 'max:190'],
            'location' => ['required', 'string', 'min:3', 'max:255'],
            'description' => ['required', 'string', 'min:15', 'max:5000'],
            'photo' => [
                // Stop at the first failure so a non-image does not also get a "dimensions" error.
                'bail',
                'nullable',
                'file',
                'mimes:'.implode(',', $uploads['image_mimes']),
                'mimetypes:'.implode(',', $uploads['image_mimetypes']),
                'max:'.$uploads['max_kb'],
                'dimensions:max_width='.$uploads['max_dimension'].',max_height='.$uploads['max_dimension'],
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $maxMb = round(config('barangayassist.uploads.max_kb') / 1024, 1);

        return [
            'barangay_id.required' => 'Select the barangay where the concern is located.',
            'barangay_id.exists' => 'Select a barangay from the list.',
            'submitter_name.required' => 'Enter your name.',
            'submitter_name.min' => 'Enter your full name.',
            'contact_number.required' => 'Enter your mobile number.',
            'contact_email.email' => 'Enter a valid email address, or leave it blank.',
            'location.required' => 'Enter the specific location, such as the purok, street, or a nearby landmark.',
            'location.min' => 'Enter a more specific location.',
            'description.required' => 'Describe the concern.',
            'description.min' => 'Describe the concern in at least 15 characters.',
            'description.max' => 'Keep the description under 5,000 characters.',
            'photo.file' => 'Attach one photo only.',
            'photo.mimes' => 'The photo must be a JPG, PNG, or WebP image.',
            'photo.mimetypes' => 'The photo must be a JPG, PNG, or WebP image.',
            'photo.max' => "The photo must not be larger than {$maxMb} MB.",
            'photo.dimensions' => 'The photo dimensions are too large.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $clean = static function (mixed $value): mixed {
            if (! is_string($value)) {
                return $value;
            }

            // Remove control characters except line breaks and tabs, then trim.
            return trim(preg_replace('/[^\P{C}\n\t]/u', '', $value) ?? '');
        };

        $email = $clean($this->input('contact_email'));

        $this->merge([
            'submitter_name' => $clean($this->input('submitter_name')),
            'contact_number' => $clean($this->input('contact_number')),
            'contact_email' => $email === '' ? null : (is_string($email) ? strtolower($email) : $email),
            'location' => $clean($this->input('location')),
            'description' => $clean($this->input('description')),
        ]);
    }
}
