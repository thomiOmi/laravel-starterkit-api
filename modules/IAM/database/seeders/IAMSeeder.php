<?php

declare(strict_types=1);

namespace Modules\IAM\Database\Seeders;

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use Illuminate\Console\Command;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\IAM\Actions\CreateSuperAdminAction;
use Modules\IAM\Database\Factories\UserFactory;
use Modules\IAM\Models\Permission;
use Modules\IAM\Models\Role;
use Modules\IAM\Models\User;
use Modules\IAM\Payloads\V1\CreateSuperAdminPayload;
use Modules\IAM\Support\SuperAdminRules;
use Spatie\Permission\PermissionRegistrar;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Seed the IAM module: permissions, roles, and users in a single run.
 *
 * Order is intentional (see Spatie laravel-permission seeding docs):
 * flush cache -> permissions -> roles -> users (roles assigned via
 * factory states) -> flush cache. Single-seeder design avoids the
 * cross-seeder race of creating users in one seeder and assigning
 * roles to them from another.
 *
 * Users are only created from prompts when an operator can answer them.
 * In production this asks for one super-admin; elsewhere it asks for the
 * demo password. Without a terminal the demo users use the factory default
 * password, and production creates no users at all.
 */
class IAMSeeder extends Seeder
{
    private const string DEMO_SUPER_ADMIN_EMAIL = 'superadmin@example.com';

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->forgetCachedPermissions();

        $this->seedPermissionsAndRoles();

        if ($this->hasTerminal()) {
            $this->seedUsersInteractively();
        } else {
            $this->seedUsersHeadless();
        }

        $this->forgetCachedPermissions();
    }

    /**
     * Whether an operator can answer prompts.
     *
     * The command input is protected, so this mirrors what Laravel's prompt
     * integration needs: a command context, a real terminal, and no
     * --no-interaction option. Tests stay headless even when run from one.
     */
    protected function hasTerminal(): bool
    {
        $command = $this->command();

        if (! $command instanceof Command || app()->runningUnitTests()) {
            return false;
        }

        if ($command->option('no-interaction') === true) {
            return false;
        }

        return defined('STDIN') && stream_isatty(STDIN);
    }

    /**
     * Flush the cached roles and permissions.
     */
    private function forgetCachedPermissions(): void
    {
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Create permissions and roles for the sanctum guard.
     */
    private function seedPermissionsAndRoles(): void
    {
        foreach (PermissionEnum::cases() as $permission) {
            Permission::query()->firstOrCreate(['name' => $permission->value, 'guard_name' => 'sanctum']);
        }

        Role::query()->firstOrCreate(['name' => RoleEnum::SuperAdmin->value, 'guard_name' => 'sanctum']);

        $admin = Role::query()->firstOrCreate(['name' => RoleEnum::Admin->value, 'guard_name' => 'sanctum']);
        $admin->givePermissionTo(PermissionEnum::cases());

        $user = Role::query()->firstOrCreate(['name' => RoleEnum::User->value, 'guard_name' => 'sanctum']);

        // Least privilege: a regular account may upload media, but must not
        // browse other accounts or other owners' private media. Self access
        // is granted by the UserPolicy and MediaPolicy owner branches.
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);
    }

    /**
     * The Artisan command running the seeder, when there is one.
     */
    private function command(): ?Command
    {
        return $this->command instanceof Command ? $this->command : null;
    }

    /**
     * Ask the operator what to create, then create it.
     */
    private function seedUsersInteractively(): void
    {
        if (app()->isProduction()) {
            $this->seedProductionSuperAdmin();

            return;
        }

        if ($this->demoAccountsExist()) {
            $this->command()?->info('Demo accounts already exist; skipping user creation.');

            return;
        }

        $password = password('Password for the demo accounts', required: true);

        $this->createDemoUsers($password);
    }

    /**
     * Create users without prompts.
     *
     * Production never falls back to the default password: it creates no
     * users and prints how to run the seeder interactively instead.
     */
    private function seedUsersHeadless(): void
    {
        if (app()->isProduction()) {
            $command = $this->command();

            $command?->warn('No users were created: seeding users in production requires an interactive terminal.');
            $command?->line('To create a super-admin, run: php artisan db:seed --class="Modules\IAM\Database\Seeders\IAMSeeder" --force');

            return;
        }

        if ($this->demoAccountsExist()) {
            $this->command()?->info('Demo accounts already exist; skipping user creation.');

            return;
        }

        $this->createDemoUsers(UserFactory::DEFAULT_PASSWORD);
    }

    /**
     * Ask for the first super-admin and create it.
     */
    private function seedProductionSuperAdmin(): void
    {
        $command = $this->command();

        $command?->warn('No demo accounts are created in production.');

        if (! confirm('Create the first super-admin now?', default: true)) {
            $command?->info('Skipped. No users were created.');

            return;
        }

        $rules = SuperAdminRules::rules();

        $name = text('Name', required: true);

        $email = text('Email', required: true, validate: fn (string $value): ?string => $this->ruleError('email', $rules['email'], Str::lower(trim($value))));

        $password = password('Password', required: true, validate: fn (string $value): ?string => $this->ruleError('password', $rules['password'], $value));

        password('Confirm password', required: true, validate: fn (string $value): ?string => $value === $password ? null : 'The password confirmation does not match.');

        try {
            $user = resolve(CreateSuperAdminAction::class)->handle(new CreateSuperAdminPayload(
                name: $name,
                email: $email,
                password: $password,
            ));
        } catch (ValidationException $validationException) {
            $messages = $validationException->validator->errors()->all();

            throw_if(! $command instanceof Command, $validationException);

            foreach ($messages as $message) {
                $command->error($message);
            }

            $command->fail('The super-admin was not created.');
        }

        $command?->info("Super-admin {$user->email} created.");
    }

    /**
     * Validate one prompt answer with the rules shared with the action.
     *
     * @param array<int, mixed> $rules
     */
    private function ruleError(string $field, array $rules, mixed $value): ?string
    {
        $validator = Validator::make([$field => $value], [$field => $rules]);

        return $validator->errors()->first($field) ?: null;
    }

    /**
     * Whether the demo super-admin already exists.
     */
    private function demoAccountsExist(): bool
    {
        return User::query()->where('email', self::DEMO_SUPER_ADMIN_EMAIL)->exists();
    }

    /**
     * Create the demo accounts with one shared password.
     */
    private function createDemoUsers(string $password): void
    {
        $hashed = Hash::make($password);

        UserFactory::new()->superAdmin()->create([
            'name'     => 'Super Admin',
            'email'    => self::DEMO_SUPER_ADMIN_EMAIL,
            'password' => $hashed,
        ]);

        UserFactory::new()->admin()->create([
            'name'     => 'Admin User',
            'email'    => 'admin@example.com',
            'password' => $hashed,
        ]);

        UserFactory::new()->user()->create([
            'name'     => 'Regular User',
            'email'    => 'user@example.com',
            'password' => $hashed,
        ]);

        UserFactory::new()->user()->unverified()->create([
            'name'     => 'Unverified User',
            'email'    => 'unverified@example.com',
            'password' => $hashed,
        ]);

        UserFactory::new()->user()->count(9)->create(['password' => $hashed]);
    }
}
