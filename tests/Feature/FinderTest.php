<?php

namespace Tests\Feature;

use App\Http\Controllers\FinderController;
use App\Leads\AddressCheck;
use App\Models\DomainFind;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinderTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_website_email_or_domain_becomes_one_domain(): void
    {
        foreach (['https://www.Example.com/contact' => 'example.com', 'ops@sea-lines.com.bd' => 'sea-lines.com.bd', 'example.co.uk.' => 'example.co.uk', 'not a domain' => null, 'localhost' => null] as $in => $want) {
            $this->assertSame($want, FinderController::domain($in), $in);
        }
    }

    public function test_found_addresses_are_listed_ready_to_add_and_a_domain_is_asked_only_once(): void
    {
        $this->actingAs(User::factory()->create());
        $calls = 0;
        $this->app->instance(AddressCheck::class, new class($calls) extends AddressCheck
        {
            public function __construct(private int &$calls) {}

            public function find(string $domain, array $names): array
            {
                $this->calls++;

                return ['ok', ["ops@{$domain}", "crewing@{$domain}"], '250 OK'];
            }
        });

        $this->post('/email-finder', ['domains' => "https://www.acme-ship.com/\nacme-ship.com"])->assertRedirect('/email-finder');
        $this->get('/email-finder')->assertOk()->assertSee("ops@acme-ship.com, acme-ship.com\ncrewing@acme-ship.com, acme-ship.com", false);
        $this->post('/email-finder', ['domains' => 'acme-ship.com']);
        $this->assertSame([1, ['ops@acme-ship.com', 'crewing@acme-ship.com']], [$calls, DomainFind::sole()->found]);

        $this->post('/email-finder', ['domains' => "a.com\nb.com\nc.com\nd.com"])->assertSessionHasErrors('domains');
        $this->put('/email-finder/names', ['finder_names' => "ops\nbad@name"])->assertSessionHasErrors('finder_names');
    }
}
