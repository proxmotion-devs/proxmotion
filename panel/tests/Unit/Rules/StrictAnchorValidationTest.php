<?php

declare(strict_types=1);

namespace Tests\Unit\Rules;

use App\Domain\Apps\InputValidator;
use App\Domain\Apps\RecipeInput;
use App\Rules\Host;
use App\Rules\Hostname;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class StrictAnchorValidationTest extends TestCase
{
    public function test_hostname_and_host_reject_trailing_newlines(): void
    {
        $this->assertTrue(Hostname::isValid('web1.example.com'));
        $this->assertFalse(Hostname::isValid("web1.example.com\n"));

        $validator = Validator::make(
            ['hostname' => "web1.example.com\n", 'host' => "pve1.example.com\n"],
            ['hostname' => [new Hostname], 'host' => [new Host]],
        );

        $this->assertTrue($validator->errors()->has('hostname'));
        $this->assertTrue($validator->errors()->has('host'));
    }

    public function test_app_input_slug_and_domain_defaults_reject_trailing_newlines(): void
    {
        $validator = new InputValidator;

        $slug = RecipeInput::fromArray([
            'key' => 'db_name',
            'label' => 'Database',
            'type' => 'slug',
            'default' => "mydb\n",
        ]);
        $domain = RecipeInput::fromArray([
            'key' => 'site_domain',
            'label' => 'Domain',
            'type' => 'domain',
            'default' => "example.com\n",
        ]);

        $this->assertNotNull($validator->problemWithDefault($slug));
        $this->assertNotNull($validator->problemWithDefault($domain));
    }
}
