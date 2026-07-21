<?php

use App\Models\Application;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::firstOrCreate(['id' => 0]));

    $this->team = Team::factory()->create();
    $this->user = User::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    session(['currentTeam' => $this->team]);

    $plainTextToken = Str::random(40);
    $token = $this->user->tokens()->create([
        'name' => 'noindex-api-test-'.Str::random(6),
        'token' => hash('sha256', $plainTextToken),
        'abilities' => ['*'],
        'team_id' => $this->team->id,
    ]);
    $this->bearerToken = $token->getKey().'|'.$plainTextToken;

    $this->server = Server::factory()->create(['team_id' => $this->team->id]);
    $this->destination = StandaloneDocker::where('server_id', $this->server->id)->first();
    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->environment = Environment::factory()->create(['project_id' => $this->project->id]);

    $this->apiHeaders = [
        'Authorization' => 'Bearer '.$this->bearerToken,
        'Content-Type' => 'application/json',
    ];

    $this->createPayload = fn (array $overrides = []) => array_merge([
        'project_uuid' => $this->project->uuid,
        'environment_name' => $this->environment->name,
        'server_uuid' => $this->server->uuid,
        'git_repository' => 'https://github.com/coollabsio/coolify-examples',
        'git_branch' => 'main',
        'build_pack' => 'dockercompose',
        'ports_exposes' => '3000',
    ], $overrides);
});

describe('POST /api/v1/applications/public noindex_domains', function () {
    test('create_application stores noindex flags for compose domains', function () {
        $response = $this->withHeaders($this->apiHeaders)
            ->postJson('/api/v1/applications/public', ($this->createPayload)([
                'docker_compose_domains' => [
                    ['name' => 'backend', 'domain' => 'https://api.example.com'],
                    ['name' => 'frontend', 'domain' => 'https://app.example.com'],
                ],
                'noindex_domains' => ['https://api.example.com'],
            ]));

        $response->assertStatus(201);

        $application = Application::whereUuid($response->json('uuid'))->firstOrFail();

        expect($application->noindexDomains()->all())->toBe(['https://api.example.com']);
    });

    test('create_application drops noindex flags for domains the application does not have', function () {
        $response = $this->withHeaders($this->apiHeaders)
            ->postJson('/api/v1/applications/public', ($this->createPayload)([
                'docker_compose_domains' => [
                    ['name' => 'backend', 'domain' => 'https://api.example.com'],
                ],
                'noindex_domains' => ['https://never-configured.example.com'],
            ]));

        $response->assertStatus(201);

        $application = Application::whereUuid($response->json('uuid'))->firstOrFail();

        // The raw request value must never be persisted as-is.
        expect($application->noindexDomains()->all())->toBeEmpty();
    });

    test('create_application stores noindex flags for fqdn domains', function () {
        $response = $this->withHeaders($this->apiHeaders)
            ->postJson('/api/v1/applications/public', ($this->createPayload)([
                'build_pack' => 'nixpacks',
                'domains' => 'https://prod.example.com,https://staging.example.com',
                'noindex_domains' => ['https://staging.example.com'],
            ]));

        $response->assertStatus(201);

        $application = Application::whereUuid($response->json('uuid'))->firstOrFail();

        expect($application->noindexDomains()->all())->toBe(['https://staging.example.com']);
    });

    test('noindex_domains must be an array', function () {
        $response = $this->withHeaders($this->apiHeaders)
            ->postJson('/api/v1/applications/public', ($this->createPayload)([
                'build_pack' => 'nixpacks',
                'noindex_domains' => 'https://staging.example.com',
            ]));

        $response->assertStatus(422);
    });
});

describe('PATCH /api/v1/applications/{uuid} noindex_domains', function () {
    test('update_by_uuid stores noindex flags for compose domains set in the same request', function () {
        $composeRaw = <<<'YAML'
services:
  backend:
    image: myapp/backend:latest
  frontend:
    image: myapp/frontend:latest
YAML;

        $application = Application::factory()->create([
            'environment_id' => $this->environment->id,
            'destination_id' => $this->destination->id,
            'destination_type' => $this->destination->getMorphClass(),
            'build_pack' => 'dockercompose',
            'docker_compose_raw' => $composeRaw,
            'fqdn' => null,
        ]);

        $response = $this->withHeaders($this->apiHeaders)
            ->patchJson("/api/v1/applications/{$application->uuid}", [
                'docker_compose_domains' => [
                    ['name' => 'backend', 'domain' => 'https://api.example.com'],
                    ['name' => 'frontend', 'domain' => 'https://app.example.com'],
                ],
                'noindex_domains' => ['https://api.example.com'],
            ]);

        $response->assertStatus(200);

        expect($application->refresh()->noindexDomains()->all())
            ->toBe(['https://api.example.com']);
    });

    test('update_by_uuid prunes a flag when the compose domain is removed', function () {
        $composeRaw = <<<'YAML'
services:
  backend:
    image: myapp/backend:latest
  frontend:
    image: myapp/frontend:latest
YAML;

        $application = Application::factory()->create([
            'environment_id' => $this->environment->id,
            'destination_id' => $this->destination->id,
            'destination_type' => $this->destination->getMorphClass(),
            'build_pack' => 'dockercompose',
            'docker_compose_raw' => $composeRaw,
            'fqdn' => null,
            'docker_compose_domains' => json_encode([
                'backend' => ['domain' => 'https://api.example.com'],
                'frontend' => ['domain' => 'https://app.example.com'],
            ]),
            'noindex_domains' => ['https://api.example.com'],
        ]);

        $response = $this->withHeaders($this->apiHeaders)
            ->patchJson("/api/v1/applications/{$application->uuid}", [
                'docker_compose_domains' => [
                    ['name' => 'frontend', 'domain' => 'https://app.example.com'],
                ],
            ]);

        $response->assertStatus(200);

        expect($application->refresh()->noindexDomains()->all())->toBeEmpty();
    });
});
