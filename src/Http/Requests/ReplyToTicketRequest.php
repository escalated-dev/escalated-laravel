<?php

namespace Escalated\Laravel\Http\Requests;

use Escalated\Laravel\Models\EscalatedSettings;
use Illuminate\Foundation\Http\FormRequest;

class ReplyToTicketRequest extends FormRequest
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
            'body' => ['required', 'string'],
            'attachments' => ['nullable', 'array', 'max:'.$maxFiles],
            'attachments.*' => ['file', 'max:'.$maxSize, 'mimes:jpg,jpeg,png,gif,webp,pdf,doc,docx,xls,xlsx,csv,txt,zip,mp4,mp3'],
        ];
    }
}
