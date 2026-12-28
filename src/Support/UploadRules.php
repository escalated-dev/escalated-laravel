<?php

namespace Escalated\Laravel\Support;

use Escalated\Laravel\Models\EscalatedSettings;

/** Validation rules for the files attached to a ticket or reply form. */
final class UploadRules
{
    /** @return array<string, list<string>> */
    public static function attachments(): array
    {
        return [
            'attachments' => ['nullable', 'array', 'max:'.EscalatedSettings::maxAttachmentsPerReply()],
            'attachments.*' => ['file', 'max:'.EscalatedSettings::maxAttachmentSizeKb(), 'mimes:jpg,jpeg,png,gif,webp,pdf,doc,docx,xls,xlsx,csv,txt,zip,mp4,mp3'],
        ];
    }
}
