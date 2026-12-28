<?php

namespace Escalated\Laravel\Http\Requests;

use Escalated\Laravel\Support\RequesterDepartments;
use Escalated\Laravel\Support\UploadRules;
use Illuminate\Foundation\Http\FormRequest;

class CreateTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:65535'],
            'priority' => ['nullable', 'in:low,medium,high,urgent,critical'],
            'department_id' => RequesterDepartments::rules(),
            ...UploadRules::attachments(),
        ];
    }
}
