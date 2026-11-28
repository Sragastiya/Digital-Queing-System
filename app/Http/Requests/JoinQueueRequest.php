<?php

namespace App\Http\Requests;

use App\Enums\QueueType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class JoinQueueRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // 65535 is the storage limit, not a restaurant party-size policy.
        return ['queue_type' => ['required', Rule::enum(QueueType::class)], 'customer_name' => ['required', 'string', 'max:120'], 'party_size' => ['required', 'integer', 'min:1', 'max:65535'],
            'phone' => ['nullable', 'string', 'max:40'], 'operation_id' => ['required', 'uuid'], 'access_token' => ['required', 'regex:/^[a-f0-9]{64}$/']];
    }

    public function attributes(): array
    {
        return __('queue.validation.attributes');
    }

    public function messages(): array
    {
        return [
            'queue_type.required' => __('queue.validation.queue_type_required'),
            'queue_type.enum' => __('queue.validation.queue_type_enum'),
            'customer_name.required' => __('queue.validation.customer_name_required'),
            'customer_name.string' => __('queue.validation.customer_name_string'),
            'customer_name.max' => __('queue.validation.customer_name_max'),
            'party_size.required' => __('queue.validation.party_size_required'),
            'party_size.integer' => __('queue.validation.party_size_integer'),
            'party_size.min' => __('queue.validation.party_size_min'),
            'party_size.max' => __('queue.validation.party_size_max'),
            'phone.string' => __('queue.validation.phone_string'),
            'phone.max' => __('queue.validation.phone_max'),
            'operation_id.required' => __('queue.validation.form_invalid'),
            'operation_id.uuid' => __('queue.validation.form_invalid'),
            'access_token.required' => __('queue.validation.form_invalid'),
            'access_token.regex' => __('queue.validation.form_invalid'),
        ];
    }
}
