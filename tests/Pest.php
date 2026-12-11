<?php

use App\Models\Makanan;
use App\Models\Minuman;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function makeUser(string $role = 'user', array $attrs = []): User
{
    return User::factory()->create([
        'phone' => '08'.fake()->unique()->numerify('##########'),
        'role' => $role,
    ] + $attrs);
}

function makeTenant(bool $active = true): Tenant
{
    return Tenant::create([
        'name' => 'Toko '.fake()->unique()->word(),
        'slug' => 'toko-'.fake()->unique()->slug(2),
        'is_active' => $active,
    ]);
}

function makeKasir(?Tenant $tenant = null): User
{
    return makeUser('tenant', ['tenant_id' => ($tenant ?? makeTenant())->id]);
}

function makeMakanan(?Tenant $tenant, array $attrs = []): Makanan
{
    return Makanan::create($attrs + [
        'name' => 'Menu '.fake()->unique()->word(),
        'slug' => 'menu-'.fake()->unique()->slug(2),
        'price' => 15000,
        'tenant_id' => $tenant?->id,
        'is_available' => true,
        'category' => 'makanan',
        'prep_minutes' => 10,
    ]);
}

function makeMinuman(?Tenant $tenant, array $attrs = []): Minuman
{
    return Minuman::create($attrs + [
        'name' => 'Minum '.fake()->unique()->word(),
        'slug' => 'minum-'.fake()->unique()->slug(2),
        'price' => 5000,
        'tenant_id' => $tenant?->id,
        'is_available' => true,
        'prep_minutes' => 10,
    ]);
}
