<?php

declare(strict_types=1);

use AlbertoArena\Truss\Doctor\Finding;
use AlbertoArena\Truss\Doctor\RuleRegistry;
use AlbertoArena\Truss\Tests\Support\SchemaBuilder;

/*
 * Finding identity is a published contract.
 *
 * A suppression file matches a finding on its code, table and column. A team
 * commits that file, so a change to what a rule reports as the table or the
 * column breaks their build on upgrade, even when the rule is otherwise right.
 * This test pins one identity per rule. A change here may ship in a minor
 * release, never in a patch, and the release notes must name the rule.
 */

/** @return array<string, SchemaBuilder> one fixture per rule code */
function identityFixtures(): array
{
    return [
        'TRUSS-INT-001' => SchemaBuilder::make()->table('logs', fn ($t) => $t->string('message')),
        'TRUSS-INT-002' => SchemaBuilder::make()->table('users', fn ($t) => $t->id())
            ->table('posts', fn ($t) => $t->id()->foreignId('user_id')),
        'TRUSS-INT-003' => SchemaBuilder::make()->table('users', fn ($t) => $t->id())
            ->table('posts', fn ($t) => $t->id()->integer('user_id')->foreign('user_id', 'users')),
        'TRUSS-INT-004' => SchemaBuilder::make()->table('users', fn ($t) => $t->id())
            ->table('posts', fn ($t) => $t->id()->foreignId('user_id')->on('users')
                ->foreign('user_id', 'users', name: 'posts_user_id_foreign_2')),
        'TRUSS-INT-007' => SchemaBuilder::make()->table('teams', fn ($t) => $t->id())
            ->table('users', fn ($t) => $t->id())
            ->table('team_user', fn ($t) => $t->id()->foreignId('team_id')->on('teams')->foreignId('user_id')->on('users')),
        'TRUSS-INT-008' => SchemaBuilder::make()->table('users', fn ($t) => $t->id()->string('code', 20)->index('code'))
            ->table('posts', fn ($t) => $t->id()->string('user_code', 20)->foreign('user_code', 'users', 'code')),
        'TRUSS-INT-009' => SchemaBuilder::make()->table('comments', fn ($t) => $t->id()
            ->string('commentable_type')->column('commentable_id', 'bigint unsigned')),
        'TRUSS-INT-010' => SchemaBuilder::make()->table('carts', fn ($t) => $t->id())
            ->table('cart_lines', fn ($t) => $t->id())
            ->table('cart_line_discount', fn ($t) => $t->id()->foreignId('cart_line_id')->on('carts')),
        'TRUSS-IDX-001' => SchemaBuilder::make(driver: 'pgsql')->table('users', fn ($t) => $t->id())
            ->table('posts', fn ($t) => $t->id()->foreignId('user_id')->on('users')),
        'TRUSS-IDX-002' => SchemaBuilder::make()->table('posts', fn ($t) => $t->id()->string('slug')
            ->index('slug', 'posts_slug_index')->index('slug', 'posts_slug_index_copy')),
        'TRUSS-IDX-003' => SchemaBuilder::make()->table('events', fn ($t) => $t->id()->string('a')->string('b')
            ->index('a', 'events_a_index')->index(['a', 'b'], 'events_a_b_index')),
        'TRUSS-IDX-004' => SchemaBuilder::make()->table('team_user', fn ($t) => $t->integer('team_id')->integer('user_id')
            ->primary(['team_id', 'user_id'])->index(['team_id', 'user_id'], 'team_user_redundant')),
        'TRUSS-IDX-005' => SchemaBuilder::make()->table('posts', fn ($t) => $t->id()->string('title')->softDeletes()),
        'TRUSS-IDX-006' => SchemaBuilder::make()->table('users', fn ($t) => $t->id()->string('email')),
        'TRUSS-TYP-001' => SchemaBuilder::make()->table('orders', fn ($t) => $t->id()->column('total', 'double')),
        'TRUSS-TYP-002' => SchemaBuilder::make()->table('users', fn ($t) => $t->id()->string('is_active')),
        'TRUSS-TYP-009' => SchemaBuilder::make()->table('users', fn ($t) => $t->id()->string('uuid')),
    ];
}

it('pins the identity every rule reports', function (string $code, string $table, ?string $column) {
    $rule = collect(RuleRegistry::default()->all())->first(fn ($rule) => $rule->code() === $code);

    $identities = array_map(
        fn (Finding $finding): array => [$finding->code, $finding->table, $finding->column],
        doctorCheck($rule, identityFixtures()[$code]->build()),
    );

    expect($identities)->toBe([[$code, $table, $column]]);
})->with([
    ['TRUSS-INT-001', 'logs', null],
    ['TRUSS-INT-002', 'posts', 'user_id'],
    ['TRUSS-INT-003', 'posts', 'user_id'],
    ['TRUSS-INT-004', 'posts', 'posts_user_id_foreign_2'],
    ['TRUSS-INT-007', 'team_user', null],
    ['TRUSS-INT-008', 'posts', 'user_code'],
    ['TRUSS-INT-009', 'comments', 'commentable_type'],
    ['TRUSS-INT-010', 'cart_line_discount', 'cart_line_id'],
    ['TRUSS-IDX-001', 'posts', 'user_id'],
    ['TRUSS-IDX-002', 'posts', 'posts_slug_index_copy'],
    ['TRUSS-IDX-003', 'events', 'events_a_index'],
    ['TRUSS-IDX-004', 'team_user', 'team_user_redundant'],
    ['TRUSS-IDX-005', 'posts', 'deleted_at'],
    ['TRUSS-IDX-006', 'users', 'email'],
    ['TRUSS-TYP-001', 'orders', 'total'],
    ['TRUSS-TYP-002', 'users', 'is_active'],
    ['TRUSS-TYP-009', 'users', 'uuid'],
]);

it('pins an identity for every registered rule', function () {
    // A new rule must add its fixture and its pinned identity above.
    $registered = array_map(fn ($rule) => $rule->code(), RuleRegistry::default()->all());

    expect(array_keys(identityFixtures()))->toEqualCanonicalizing($registered);
});
