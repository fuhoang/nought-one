<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreCardEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'event_type' => ['required', 'string', Rule::in(['view', 'link_click'])],
            'link_id' => ['sometimes', 'required', 'uuid', 'prohibited_unless:event_type,link_click'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (array_diff(array_keys($this->all()), ['event_type', 'link_id'])) {
                $validator->errors()->add('payload', 'Only event_type and link_id may be supplied.');
            }
        }];
    }
}
