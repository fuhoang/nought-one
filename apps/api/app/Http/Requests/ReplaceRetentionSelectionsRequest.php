<?php

namespace App\Http\Requests;

use App\Services\CardAvailability;
use Illuminate\Foundation\Http\FormRequest;

final class ReplaceRetentionSelectionsRequest extends FormRequest
{
    public function validationData(): array
    {
        // Laravel decodes JSON objects to associative arrays, including objects with numeric keys.
        // Preserve the distinction between an actual list and an object at the HTTP boundary.
        $body = json_decode($this->getContent());
        $data = $this->json()->all();
        foreach (['expected_selections', 'selections'] as $field) {
            if (! is_array($body->{$field} ?? null)) {
                if (array_key_exists($field, $data)) {
                    $data[$field] = null;
                }

                continue;
            }

            foreach ($data[$field] as $index => $selection) {
                if (is_array($selection) && is_string($selection['card_id'] ?? null)) {
                    $data[$field][$index]['card_id'] = strtolower($selection['card_id']);
                }
            }
        }

        return $data;
    }

    public function rules(): array
    {
        $rules = [];
        foreach (['expected_selections', 'selections'] as $field) {
            $rules[$field] = ['present', 'array', 'list', 'max:'.CardAvailability::MAX_RETENTION_SELECTIONS];
            $rules[$field.'.*'] = ['array:slot,card_id', 'required_array_keys:slot,card_id'];
            $rules[$field.'.*.slot'] = ['bail', 'required', 'integer:strict', 'between:1,'.CardAvailability::MAX_RETENTION_SELECTIONS, 'distinct:strict'];
            $rules[$field.'.*.card_id'] = ['bail', 'required', 'string', 'uuid', 'distinct:strict'];
        }

        return $rules;
    }

    /** @return array<int, string> */
    public function slots(string $field): array
    {
        $slots = [];
        foreach ($this->validated($field) as $selection) {
            $slots[$selection['slot']] = $selection['card_id'];
        }
        ksort($slots);

        return $slots;
    }
}
