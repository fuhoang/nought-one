<?php

namespace App\Http\Requests;

use App\Models\Card;
use App\Support\CardAppearance;
use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreCardRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('create', Card::class);
    }

    public function rules(): array
    {
        return [
            'slug' => ['bail', 'required', 'string', 'max:100', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::notIn($this->reservedSlugs()), Rule::unique(Card::class, 'slug')],
            'display_name' => ['required', 'string', 'max:150'],
            'job_title' => ['nullable', 'string', 'max:150'],
            'company' => ['nullable', 'string', 'max:150'],
            'bio' => ['nullable', 'string'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'website' => ['nullable', 'url:http,https', 'max:2048'],
            'location' => ['nullable', 'string', 'max:255'],
            'template_key' => ['sometimes', 'required', Rule::in([...CardAppearance::TEMPLATES, ...CardAppearance::PREMIUM_TEMPLATES])],
            'is_published' => ['sometimes', 'required', 'boolean'],
            'theme_settings' => ['sometimes', 'nullable', 'array:mode,accent', 'required_array_keys:mode,accent'],
            'theme_settings.mode' => ['required_with:theme_settings', 'string', Rule::in(CardAppearance::MODES)],
            'theme_settings.accent' => ['bail', 'required_with:theme_settings', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! in_array($value, CardAppearance::ACCENTS, true) && ! CardAppearance::isCustomAccent($value)) {
                    $fail('Choose a preset accent or a six-digit hex colour.');
                }
            }],
            'user_id' => ['missing'],
            'qr_settings' => ['sometimes', 'required', 'array:foreground,background,include_logo', 'required_array_keys:foreground,background,include_logo'],
            'qr_settings.foreground' => ['required_with:qr_settings', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'qr_settings.background' => ['required_with:qr_settings', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'qr_settings.include_logo' => ['required_with:qr_settings', 'boolean:strict'],
            'id' => ['missing'],
        ];
    }

    public function messages(): array
    {
        return ['slug.not_in' => 'This URL slug is reserved. Please choose another.'];
    }

    protected function reservedSlugs(): array
    {
        return [
            'api', 'c', 'dashboard', 'email', 'forgot-password', 'health',
            'login', 'logout', 'ready', 'register', 'reset-password',
            'sanctum', 'up', 'verify-email',
        ];
    }
}
