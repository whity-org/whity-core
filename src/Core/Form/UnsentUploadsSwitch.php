<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Core\Settings\GlobalSettingsRepository;

/**
 * Whether this installation deletes files attached to forms that were never sent
 * by itself, once an hour (WHIT-1913). OFF UNTIL SOMEBODY TURNS IT ON: a deletion
 * can't be undone, so an update alone never starts it. `form-uploads:sweep` turns
 * it on, and only for whoever has read how many files that is.
 *
 * Kept in `app_settings` under an internal key, outside the settings registry, so
 * the settings page and its API can't change it. Read on each run: worker-safe.
 */
final class UnsentUploadsSwitch
{
    public const KEY = 'forms.delete_unsent_uploads';

    public function __construct(private readonly GlobalSettingsRepository $settings)
    {
    }

    /** Anything but the exact word is off. */
    public function on(): bool
    {
        return $this->settings->get(self::KEY) === 'on';
    }

    public function set(bool $on): void
    {
        if ($on) {
            $this->settings->set(self::KEY, 'on');
        } else {
            $this->settings->delete(self::KEY);
        }
    }
}
