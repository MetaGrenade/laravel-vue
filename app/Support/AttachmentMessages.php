<?php

namespace App\Support;

/**
 * The words for a file that the rules of a request refused (a ticket, a reply, a forum post).
 *
 * Laravel's own messages name the field by its key ("The attachments.1 field must not be greater than 10240 kilobytes", "The attachments.0
 * field must be a file of type:" and then the twelve media types), which says nothing a person can use. These say which file (`:position`
 * is its place among the files that were chosen, so the second is "File 2") and what is wrong with it, in the size a person thinks in.
 * They are keyed for a request's `messages()`, or for the second argument of `validate()`.
 */
final class AttachmentMessages
{
    /**
     * @param  bool  $checksType  Whether the rules refuse a file by its type (`mimetypes`). The forum looks at the type itself, after
     *                            the rules, and says so in its own words (`forms.forum.attachment_type`).
     * @return array<string, string>
     */
    public static function for(int $maxFiles, int $maxKilobytes, bool $checksType = false): array
    {
        $messages = [
            'attachments.max' => trans_choice('forms.attachments.too_many', $maxFiles, ['max' => $maxFiles]),
            'attachments.*.max' => __('forms.attachments.too_large', ['size' => self::size($maxKilobytes)]),
            'attachments.*.uploaded' => __('forms.attachments.not_uploaded'),
        ];

        if ($checksType) {
            $messages['attachments.*.mimetypes'] = __('forms.attachments.wrong_type');
        }

        return $messages;
    }

    /**
     * A size in kilobytes as a person says it: "1 KB", "10 MB", "1.4 MB". A fraction is cut and not rounded, so that "larger than" is
     * true of every file that was refused.
     */
    public static function size(int $kilobytes): string
    {
        if ($kilobytes < 1024) {
            return $kilobytes.' KB';
        }

        $megabytes = floor($kilobytes / 1024 * 10) / 10;

        return rtrim(rtrim(number_format($megabytes, 1, '.', ''), '0'), '.').' MB';
    }
}
