<?php

namespace App\Http\Requests\Attendance;

use Illuminate\Foundation\Http\FormRequest;

/**
 * An overtime claim (web and mobile share it): HOURLY on a working day (`minutes`), or DAY on a holiday / rest day
 * (`compensation`). The date rules (which kind, eligible minutes, credit) and the clarity of the document are decided by the
 * service; here only the shape is checked. A supporting document is required (hourly claims: per config, default on).
 */
class StoreOvertimeClaimRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user();
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date', 'before_or_equal:today'],
            // A day claim names its compensation; an hourly claim names its minutes (paid as overtime).
            'compensation' => ['required_without:minutes', 'nullable', 'in:payment,replacement'],
            'minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'reason' => ['nullable', 'string', 'max:500'],
            // Day claims always need a document; hourly claims too unless HR switched it off (the service enforces both).
            'attachment_tokens' => [config('overtime_claims.hourly.document_required', true) ? 'required' : 'nullable', 'array', 'min:1', 'max:'.config('attachments.limits.max_files')],
            'attachment_tokens.*' => ['string'],
        ];
    }

    public function messages(): array
    {
        return [
            'attachment_tokens.required' => __('attachments.errors.required'),
            'attachment_tokens.min' => __('attachments.errors.required'),
            'compensation.required_without' => __('overtime.refused.compensation_required'),
        ];
    }
}
