<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ReorderCardLinksRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('update', $this->route('card'));
    }

    public function validationData(): array
    {
        $data = parent::validationData();

        // Do not let a JSON object with numeric keys stand in for an array.
        if ($this->isJson() && array_key_exists('link_ids', $data)
            && ! is_array(json_decode($this->getContent())->link_ids ?? null)) {
            $data['link_ids'] = null;
        }

        return $data;
    }

    public function rules(): array
    {
        return [
            'link_ids' => [
                'bail', 'present', 'array', 'list',
                function (string $attribute, array $ids, Closure $fail): void {
                    // Bound validation without imposing a new limit on existing cards.
                    if (count($ids) > $this->route('card')->links()->count()) {
                        $fail('Provide every link belonging to this card exactly once.');

                        return;
                    }

                    foreach ($ids as $id) {
                        if (! Str::isUuid($id)) {
                            $fail('Each link ID must be a valid UUID.');

                            return;
                        }
                    }
                },
            ],
        ];
    }
}
