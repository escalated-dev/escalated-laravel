<?php

namespace Escalated\Laravel\Http\Requests;

use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\EscalatedSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $maxSize = EscalatedSettings::maxAttachmentSizeKb();
        $maxFiles = EscalatedSettings::maxAttachmentsPerReply();

        return [
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'priority' => ['nullable', 'in:low,medium,high,urgent,critical'],
            'department_id' => ['nullable', Rule::exists(Department::class, 'id')],
            'attachments' => ['nullable', 'array', 'max:'.$maxFiles],
            'attachments.*' => ['file', 'max:'.$maxSize, 'mimes:jpg,jpeg,png,gif,webp,pdf,doc,docx,xls,xlsx,csv,txt,zip,mp4,mp3'],
        ];
    }
}
