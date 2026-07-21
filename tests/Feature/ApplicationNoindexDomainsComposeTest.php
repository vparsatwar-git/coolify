<?php

use App\Livewire\Project\Application\General;
use App\Models\Application;
use App\Models\Environment;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\ServerSetting;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use phpseclib3\Crypt\EC;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);

    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->environment = Environment::factory()->create([
        'project_id' => $this->project->id,
    ]);

    $ecKey = EC::createKey('Ed25519');

    $privateKey = PrivateKey::create([
        'name' => 'test-key',
        'private_key' => $ecKey->toString('OpenSSH'),
        'team_id' => $this->team->id,
    ]);

    $this->server = Server::factory()->create([
        'team_id' => $this->team->id,
        'private_key_id' => $privateKey->id,
    ]);

    ServerSetting::create([
        'server_id' => $this->server->id,
        'wildcard_domain' => 'http://127.0.0.1.sslip.io',
    ]);

    $this->destination = StandaloneDocker::factory()->create([
        'server_id' => $this->server->id,
        'network' => 'test-network-'.fake()->uuid(),
    ]);

    $this->composeRaw = <<<'YAML'
services:
  backend:
    image: myapp/backend:latest
  frontend:
    image: myapp/frontend:latest
YAML;

    $this->composeApplication = function (array $domains, array $attributes = []) {
        return Application::factory()->create(array_merge([
            'environment_id' => $this->environment->id,
            'destination_id' => $this->destination->id,
            'destination_type' => StandaloneDocker::class,
            'build_pack' => 'dockercompose',
            'docker_compose_raw' => $this->composeRaw,
            'fqdn' => null,
            'docker_compose_domains' => json_encode($domains),
        ], $attributes));
    };
});

describe('Application noindex domains on the Docker Compose build pack', function () {
    test('a compose flag is kept only for a domain one of the compose services actually has', function () {
        $application = ($this->composeApplication)([
            'backend' => ['domain' => 'https://api.example.com'],
            'frontend' => ['domain' => 'https://app.example.com'],
        ]);

        $application->setNoindexDomains([
            'https://api.example.com',
            'https://never-configured.example.com',
        ]);
        $application->save();

        expect($application->refresh()->noindexDomains()->all())
            ->toBe(['https://api.example.com']);
    });

    test('flags span multiple compose services', function () {
        $application = ($this->composeApplication)([
            'backend' => ['domain' => 'https://api.example.com'],
            'frontend' => ['domain' => 'https://app.example.com'],
        ]);

        $application->setNoindexDomains([
            'https://api.example.com',
            'https://app.example.com',
        ]);
        $application->save();

        expect($application->refresh()->noindexDomains()->all())
            ->toBe(['https://api.example.com', 'https://app.example.com']);
    });

    test('removing a compose domain prunes its flag', function () {
        $application = ($this->composeApplication)([
            'backend' => ['domain' => 'https://api.example.com'],
            'frontend' => ['domain' => 'https://app.example.com'],
        ], ['noindex_domains' => ['https://api.example.com']]);

        $application->docker_compose_domains = json_encode([
            'frontend' => ['domain' => 'https://app.example.com'],
        ]);
        $application->save();

        expect($application->refresh()->noindexDomains()->all())->toBeEmpty();
    });

    test('clearing a compose service domain prunes its flag', function () {
        $application = ($this->composeApplication)([
            'backend' => ['domain' => 'https://api.example.com'],
            'frontend' => ['domain' => 'https://app.example.com'],
        ], ['noindex_domains' => ['https://api.example.com']]);

        // The UI keeps the service key and empties the domain, rather than
        // dropping the key outright.
        $application->docker_compose_domains = json_encode([
            'backend' => ['domain' => ''],
            'frontend' => ['domain' => 'https://app.example.com'],
        ]);
        $application->save();

        expect($application->refresh()->noindexDomains()->all())->toBeEmpty();
    });

    test('switching the build pack away from dockercompose prunes compose flags', function () {
        $application = ($this->composeApplication)([
            'backend' => ['domain' => 'https://api.example.com'],
        ], ['noindex_domains' => ['https://api.example.com']]);

        $application->build_pack = 'nixpacks';
        $application->save();

        expect($application->refresh()->noindexDomains()->all())->toBeEmpty();
    });

    test('a compose flag survives a save that does not touch the domains', function () {
        $application = ($this->composeApplication)([
            'backend' => ['domain' => 'https://api.example.com'],
        ], ['noindex_domains' => ['https://api.example.com']]);

        $application->name = 'renamed';
        $application->save();

        expect($application->refresh()->noindexDomains()->all())
            ->toBe(['https://api.example.com']);
    });

    test('a domain shared by two compose services keeps a single flag', function () {
        $application = ($this->composeApplication)([
            'backend' => ['domain' => 'https://api.example.com'],
            'frontend' => ['domain' => 'https://api.example.com'],
        ]);

        $application->setNoindexDomains(['https://api.example.com']);
        $application->save();

        expect($application->refresh()->noindexDomains()->all())
            ->toBe(['https://api.example.com'])
            ->and($application->isDomainNoindexed('https://api.example.com'))->toBeTrue();
    });

    test('a compose flag is not pruned by a domain that only differs by path', function () {
        $application = ($this->composeApplication)([
            'backend' => ['domain' => 'https://example.com/api'],
            'frontend' => ['domain' => 'https://example.com/'],
        ]);

        $application->setNoindexDomains(['https://example.com/api']);
        $application->save();

        expect($application->refresh()->noindexDomains()->all())
            ->toBe(['https://example.com/api'])
            ->and($application->isDomainNoindexed('https://example.com/'))->toBeFalse();
    });

    test('the compose Livewire toggle persists the flag', function () {
        $application = ($this->composeApplication)([
            'backend' => ['domain' => 'https://api.example.com'],
            'frontend' => ['domain' => 'https://app.example.com'],
        ]);

        Livewire::test(General::class, ['application' => $application])
            ->assertSuccessful()
            ->set('noindexDomains', ['https://api.example.com'])
            ->call('updateNoindexDomains')
            ->assertDispatched('success');

        expect($application->refresh()->noindexDomains()->all())
            ->toBe(['https://api.example.com']);
    });

    test('the compose noindex section renders a checkbox per service domain', function () {
        $application = ($this->composeApplication)([
            'backend' => ['domain' => 'https://api.example.com'],
            'frontend' => ['domain' => 'https://app.example.com'],
        ]);

        Livewire::test(General::class, ['application' => $application])
            ->assertSuccessful()
            ->assertSee('Search Engine Indexing')
            ->assertSeeHtml('value="https://api.example.com"')
            ->assertSeeHtml('value="https://app.example.com"');
    });

    test('the compose noindex section renders even when container labels are not readonly', function () {
        $application = ($this->composeApplication)([
            'backend' => ['domain' => 'https://api.example.com'],
        ]);
        $application->settings->update(['is_container_label_readonly_enabled' => false]);

        // Unlike the fqdn build packs, the compose deploy path emits the routing
        // labels unconditionally, so the toggle stays meaningful here.
        Livewire::test(General::class, ['application' => $application])
            ->assertSuccessful()
            ->assertSee('Search Engine Indexing')
            ->assertSeeHtml('value="https://api.example.com"');
    });

    test('updateNoindexDomains does not reset labels for a compose application', function () {
        $application = ($this->composeApplication)([
            'backend' => ['domain' => 'https://api.example.com'],
        ]);
        $application->settings->update(['is_container_label_readonly_enabled' => true]);
        $application->custom_labels = base64_encode('untouched');
        $application->save();

        Livewire::test(General::class, ['application' => $application])
            ->assertSuccessful()
            ->set('noindexDomains', ['https://api.example.com'])
            ->call('updateNoindexDomains')
            ->assertDispatched('success')
            ->assertNotDispatched('error');

        expect($application->refresh()->custom_labels)->toBe(base64_encode('untouched'));
    });
});
