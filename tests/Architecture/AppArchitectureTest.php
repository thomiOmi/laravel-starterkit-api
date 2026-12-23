<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\ServiceProvider;

$architectureModuleNamespaces = architectureModuleNamespaces();

/*
|--------------------------------------------------------------------------
| App shared layer
|--------------------------------------------------------------------------
*/

arch('app contracts should be interfaces')
    ->expect('App\Contracts')
    ->toBeInterfaces();

arch('app concerns should be traits')
    ->expect('App\Concerns')
    ->toBeTraits();

arch('app enums should be enums')
    ->expect('App\Enums')
    ->toBeEnums();

/*
|--------------------------------------------------------------------------
| App future components (Pest Laravel preset compatibility)
|--------------------------------------------------------------------------
|
| These rules mirror the Pest "Laravel" preset (pestphp/pest
| ArchPresets\Laravel). Every preset rule is included, even for folders
| that do not exist yet: arch() treats an empty namespace as a no-op, so
| the rules pass trivially until a folder is introduced, then enforce the
| convention from day one.
|
| Deviations from the preset are limited to:
| - App\Http toOnlyBeUsedIn is widened to include Modules (the public
|   seam), App\Providers, and Tests.
| - App\Providers not->toBeUsed ignores Modules (providers bootstrap
|   module features through service providers).
|
*/

arch('app policies should have Policy suffix')
    ->expect('App\Policies')
    ->classes()
    ->toHaveSuffix('Policy');

arch('app traits should be traits')
    ->expect('App\Traits')
    ->toBeTraits();

arch('app mail should be queued mailables')
    ->expect('App\Mail')
    ->classes()
    ->toExtend(Mailable::class)
    ->toImplement(ShouldQueue::class);

arch('app jobs should be queued with handle')
    ->expect('App\Jobs')
    ->classes()
    ->toImplement(ShouldQueue::class)
    ->toHaveMethod('handle');

arch('app listeners should have handle method')
    ->expect('App\Listeners')
    ->toHaveMethod('handle');

arch('app attributes should be contextual attributes')
    ->expect('App\Attributes')
    ->classes()
    ->toImplement(ContextualAttribute::class)
    ->toHaveAttribute(Attribute::class)
    ->toHaveMethod('resolve');

/*
|--------------------------------------------------------------------------
| App http layer
|--------------------------------------------------------------------------
*/

arch('app http should only be used in allowed layers')
    ->expect('App\Http')
    ->toOnlyBeUsedIn(['App\Http', 'App\Providers', ...$architectureModuleNamespaces, 'Tests']);

arch('app http controllers should have Controller suffix')
    ->expect('App\Http\Controllers')
    ->classes()
    ->toHaveSuffix('Controller');

arch('app http controllers should only have standard methods')
    ->expect('App\Http\Controllers')
    ->not->toHavePublicMethodsBesides(['__construct', '__invoke', 'index', 'show', 'create', 'store', 'edit', 'update', 'destroy', 'middleware']);

arch('app http middleware should have handle method')
    ->expect('App\Http\Middleware')
    ->classes()
    ->toHaveMethod('handle');

arch('app http middleware should not have Middleware suffix')
    ->expect('App\Http\Middleware')
    ->classes()
    ->not->toHaveSuffix('Middleware');

arch('app http requests should extend FormRequest and have rules')
    ->expect('App\Http\Requests')
    ->classes()
    ->toExtend(FormRequest::class)
    ->toHaveMethod('rules');

arch('app http requests should have Request suffix')
    ->expect('App\Http\Requests')
    ->toHaveSuffix('Request');

arch('app http responses should implement Responsable')
    ->expect('App\Http\Responses')
    ->classes()
    ->toImplement(Responsable::class);

/*
|--------------------------------------------------------------------------
| App models, notifications, commands and providers
|--------------------------------------------------------------------------
*/

arch('app models should extend Eloquent Model')
    ->expect('App\Models')
    ->classes()
    ->toExtend(Model::class);

arch('app models should not have Model suffix')
    ->expect('App\Models')
    ->classes()
    ->not->toHaveSuffix('Model');

arch('app notifications should extend Notification')
    ->expect('App\Notifications')
    ->classes()
    ->toExtend(Notification::class);

arch('app commands should extend Command and have handle')
    ->expect('App\Console\Commands')
    ->classes()
    ->toExtend(Command::class)
    ->toHaveMethod('handle');

arch('app commands should have Command suffix')
    ->expect('App\Console\Commands')
    ->classes()
    ->toHaveSuffix('Command');

arch('app providers should extend ServiceProvider')
    ->expect('App\Providers')
    ->classes()
    ->toExtend(ServiceProvider::class);

arch('app providers should have ServiceProvider suffix')
    ->expect('App\Providers')
    ->toHaveSuffix('ServiceProvider');

arch('app providers should not be used')
    ->expect('App\Providers')
    ->classes()
    ->not->toBeUsed()
    ->ignoring($architectureModuleNamespaces);

/*
|--------------------------------------------------------------------------
| App namespace boundaries
|--------------------------------------------------------------------------
*/

arch('app classes should not be enums outside App\Enums')
    ->expect('App')
    ->not->toBeEnums()
    ->ignoring('App\Enums');

arch('app classes should not implement Throwable outside App\Exceptions')
    ->expect('App')
    ->not->toImplement(Throwable::class)
    ->ignoring('App\Exceptions');

arch('app exceptions should implement Throwable')
    ->expect('App\Exceptions')
    ->classes()
    ->toImplement(Throwable::class)
    ->ignoring('App\Exceptions\Handler');

arch('app classes should not extend Model outside App\Models')
    ->expect('App')
    ->not->toExtend(Model::class)
    ->ignoring('App\Models');

arch('app classes should not extend FormRequest outside App\Http\Requests')
    ->expect('App')
    ->not->toExtend(FormRequest::class)
    ->ignoring('App\Http\Requests');

arch('app classes should not extend Command outside App\Console\Commands')
    ->expect('App')
    ->not->toExtend(Command::class)
    ->ignoring('App\Console\Commands');

arch('app classes should not extend Notification outside App\Notifications')
    ->expect('App')
    ->not->toExtend(Notification::class)
    ->ignoring('App\Notifications');

arch('app classes should not extend ServiceProvider outside App\Providers')
    ->expect('App')
    ->not->toExtend(ServiceProvider::class)
    ->ignoring('App\Providers');

arch('app Controller suffix should only be used in App\Http\Controllers')
    ->expect('App')
    ->not->toHaveSuffix('Controller')
    ->ignoring('App\Http\Controllers');

arch('app ServiceProvider suffix should only be used in App\Providers')
    ->expect('App')
    ->not->toHaveSuffix('ServiceProvider')
    ->ignoring('App\Providers');
