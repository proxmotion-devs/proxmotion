<?php

declare(strict_types=1);

use Illuminate\Support\Env;

function mailFromAddressWith(?string $value): mixed
{
    $repository = Env::getRepository();
    $previous = $repository->get('MAIL_FROM_ADDRESS');

    $value === null ? $repository->clear('MAIL_FROM_ADDRESS') : $repository->set('MAIL_FROM_ADDRESS', $value);

    try {
        return (require dirname(__DIR__, 3).'/config/mail.php')['from']['address'];
    } finally {
        $previous === null ? $repository->clear('MAIL_FROM_ADDRESS') : $repository->set('MAIL_FROM_ADDRESS', $previous);
    }
}

it('falls back to a sender address when MAIL_FROM_ADDRESS is empty', function (): void {
    expect(mailFromAddressWith(''))->toBe('hello@example.com')
        ->and(mailFromAddressWith(null))->toBe('hello@example.com')
        ->and(mailFromAddressWith('panel@example.org'))->toBe('panel@example.org');
});
