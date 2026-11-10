<?php

namespace App\Http\Requests\Staff;

use App\Models\EventRequest;
use Illuminate\Foundation\Http\FormRequest;

/** A staff-only internal note on an event request (E1). */
class StoreEventRequestNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var EventRequest $eventRequest */
        $eventRequest = $this->route('eventRequest');

        return $this->user()->can('addNote', $eventRequest);
    }

    protected function prepareForValidation(): void
    {
        $note = $this->input('note');
        $this->merge(['note' => is_string($note) ? trim($note) : $note]);
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return ['note' => ['required', 'string', 'min:3', 'max:2000']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'note.required' => 'Write the note.',
            'note.min' => 'Write a note of at least 3 characters.',
            'note.max' => 'Keep the note under 2,000 characters.',
        ];
    }
}
