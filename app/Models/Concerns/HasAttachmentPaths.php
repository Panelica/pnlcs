<?php

namespace App\Models\Concerns;

trait HasAttachmentPaths
{
    /**
     * The files on this message. One column holds them: an upload stores one
     * path, mail import stores several separated by commas.
     *
     * @return list<string>
     */
    public function attachmentPaths(): array
    {
        return array_values(array_filter(explode(',', (string) $this->attachment)));
    }
}
