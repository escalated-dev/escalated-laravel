<?php

namespace Escalated\Laravel\Http\Requests;

use Escalated\Laravel\Support\UploadRules;
use Illuminate\Foundation\Http\FormRequest;

class ReplyToTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:65535'],
            ...UploadRules::attachments(),
        ];
    }
}
