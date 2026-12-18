<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

class PanelSettingsRecipientsValidationTest extends AdminTestCase
{
    public function test_non_string_notification_recipients_returns_validation_error_instead_of_500(): void
    {
        $this->put(route('admin.settings.update', 'notifications'), [
            'notifications_enabled' => true,
            'notification_recipients' => ['admin@example.com'],
        ])->assertSessionHasErrors('notification_recipients');
    }
}
