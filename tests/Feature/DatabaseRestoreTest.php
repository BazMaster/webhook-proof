<?php

declare(strict_types=1);

namespace WebhookProof\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use WebhookProof\Exceptions\CannotProve;
use WebhookProof\Snapshot\Database;
use WebhookProof\Tests\TestCase;

final class DatabaseRestoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('folders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('folders');
            $table->string('name');
            $table->boolean('open')->default(false);
            $table->double('size')->default(0.1);
            $table->json('settings')->nullable();
            $table->binary('icon')->nullable();
        });
        Schema::create('folder_user', function (Blueprint $table): void {
            $table->foreignId('folder_id')->constrained('folders')->cascadeOnDelete();
            $table->string('user');
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('folder_user');
        Schema::dropIfExists('folders');

        parent::tearDown();
    }

    public function test_it_restores_changed_new_and_deleted_rows_with_foreign_keys(): void
    {
        DB::table('folders')->insert(['id' => 1, 'name' => 'root', 'open' => true, 'settings' => '{"a": 1}']);
        DB::table('folders')->insert(['id' => 2, 'name' => 'child', 'parent_id' => 1]);
        DB::table('folders')->insert(['id' => 3, 'name' => 'grandchild', 'parent_id' => 2]);
        DB::table('folder_user')->insert([['folder_id' => 3, 'user' => 'a'], ['folder_id' => 3, 'user' => 'a']]);

        $database = new Database(DB::connection());
        $snapshot = $database->snapshot();

        DB::table('folder_user')->delete();
        DB::table('folders')->where('id', 3)->delete();
        DB::table('folders')->where('id', 2)->delete();
        DB::table('folders')->insert(['id' => 10, 'name' => 'new', 'parent_id' => 1]);
        DB::table('folders')->insert(['id' => 11, 'name' => 'new child', 'parent_id' => 10]);
        DB::table('folders')->where('id', 1)->update(['parent_id' => 11, 'open' => false, 'size' => 3.7]);
        DB::table('folder_user')->insert(['folder_id' => 11, 'user' => 'b']);

        $database->restore($snapshot);

        $this->assertSame(['root', 'child', 'grandchild'], DB::table('folders')->orderBy('id')->pluck('name')->all());
        $this->assertNull(DB::table('folders')->where('id', 1)->value('parent_id'));
        $this->assertEquals(1, DB::table('folders')->where('id', 1)->value('open'));
        $this->assertSame(0.1, (float) DB::table('folders')->where('id', 1)->value('size'));
        $this->assertSame(2, DB::table('folder_user')->where(['folder_id' => 3, 'user' => 'a'])->count());
        $this->assertTrue($database->snapshot()->sameAs($snapshot));
    }

    public function test_it_restores_binary_values(): void
    {
        $bytes = "\x00\xff\xfe'\\";
        DB::table('folders')->insert(['id' => 1, 'name' => 'root']);
        DB::connection()->getPdo()->prepare('update folders set icon = ? where id = 1')->execute([
            DB::getDriverName() === 'pgsql' ? '\x'.bin2hex($bytes) : $bytes,
        ]);
        $database = new Database(DB::connection());
        $snapshot = $database->snapshot();

        DB::table('folders')->delete();
        $database->restore($snapshot);

        $this->assertTrue($database->snapshot()->sameAs($snapshot));
    }

    public function test_it_restores_unique_values_that_were_swapped(): void
    {
        DB::table('accounts')->insert([['id' => 1, 'stripe_id' => 'a'], ['id' => 2, 'stripe_id' => 'b']]);
        $database = new Database(DB::connection());
        $snapshot = $database->snapshot();

        DB::table('accounts')->where('id', 1)->update(['stripe_id' => 'x']);
        DB::table('accounts')->where('id', 2)->update(['stripe_id' => 'a']);
        DB::table('accounts')->where('id', 1)->update(['stripe_id' => 'b']);
        $database->restore($snapshot);

        $this->assertSame([1 => 'a', 2 => 'b'], DB::table('accounts')->orderBy('id')->pluck('stripe_id', 'id')->all());
    }

    public function test_it_ends_when_a_trigger_changes_every_update(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('The trigger is written for PostgreSQL.');
        }

        DB::statement('create table notes (id int primary key, name text, changed_at timestamp(6))');
        DB::statement('create or replace function touch_note() returns trigger as $$ begin new.changed_at = clock_timestamp(); return new; end $$ language plpgsql');
        DB::statement('create trigger touch before update on notes for each row execute function touch_note()');

        try {
            DB::table('notes')->insert(['id' => 1, 'name' => 'one', 'changed_at' => '2026-01-01 00:00:00']);
            $database = new Database(DB::connection());
            $snapshot = $database->snapshot();

            DB::table('notes')->update(['name' => 'changed']);
            $database->restore($snapshot);

            $this->assertTrue($database->snapshot()->sameAs($snapshot));
        } finally {
            DB::statement('drop table notes');
            DB::statement('drop function touch_note');
        }
    }

    public function test_a_failed_restore_does_not_lose_rows(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('The trigger is written for PostgreSQL.');
        }

        DB::statement('create table notes (id int primary key, name text, changed_at timestamp(6))');
        DB::statement('create table note_lines (id int primary key, note_id int references notes on delete cascade)');
        DB::statement('create or replace function touch_note() returns trigger as $$ begin new.changed_at = clock_timestamp(); return new; end $$ language plpgsql');
        DB::statement('create trigger touch before insert or update on notes for each row execute function touch_note()');

        try {
            DB::table('notes')->insert(['id' => 1, 'name' => 'one']);
            DB::table('note_lines')->insert([['id' => 1, 'note_id' => 1], ['id' => 2, 'note_id' => 1]]);
            $database = new Database(DB::connection());
            $snapshot = $database->snapshot();
            DB::table('notes')->update(['name' => 'changed']);

            try {
                $database->restore($snapshot);
                $this->fail('The trigger makes a full restore impossible.');
            } catch (CannotProve $exception) {
                $this->assertStringContainsString('these tables: notes.', $exception->getMessage());
            }

            $this->assertSame('one', DB::table('notes')->value('name'));
            $this->assertSame(2, DB::table('note_lines')->count());
        } finally {
            DB::statement('drop table note_lines');
            DB::statement('drop table notes');
            DB::statement('drop function touch_note');
        }
    }

    public function test_it_restores_identity_columns_of_postgresql(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Only PostgreSQL has them.');
        }

        DB::statement('create table counters (id bigint generated always as identity primary key, name text)');

        try {
            DB::table('counters')->insert([['name' => 'one'], ['name' => 'two']]);
            $database = new Database(DB::connection());
            $snapshot = $database->snapshot();

            DB::table('counters')->where('name', 'one')->update(['name' => 'changed']);
            DB::table('counters')->where('name', 'two')->delete();
            $database->restore($snapshot);

            $this->assertSame([1 => 'one', 2 => 'two'], DB::table('counters')->orderBy('id')->pluck('name', 'id')->all());
        } finally {
            DB::statement('drop table counters');
        }
    }

    public function test_it_refuses_big_tables(): void
    {
        DB::table('folders')->insert([['name' => 'a'], ['name' => 'b'], ['name' => 'c']]);

        $this->expectException(CannotProve::class);
        $this->expectExceptionMessage('"folders" has more than 2 rows');

        (new Database(DB::connection(), maxRowsPerTable: 2))->snapshot();
    }
}
