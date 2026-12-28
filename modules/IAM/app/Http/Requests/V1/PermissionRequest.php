<?php

declare(strict_types=1);

namespace Modules\IAM\Http\Requests\V1;

use App\Contracts\Identity;
use App\Enums\PermissionEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\Unique;
use Modules\IAM\Payloads\V1\PermissionPayload;

final class PermissionRequest extends FormRequest
{
    /** The route permission, resolved once for both authorize() and rules(). */
    private ?Model $targetPermission = null;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        /** @var Identity $user */
        if ($this->isMethod('POST')) {
            /** @var class-string<Model> $permissionModel */
            $permissionModel = config()->string('permission.models.permission');

            return $user->can('create', $permissionModel);
        }

        $permission = $this->targetPermission();

        if ($permission instanceof Model) {
            return $user->can('update', $permission);
        }

        return $user->can(PermissionEnum::PermissionEdit->value);
    }

    /**
     * @return array<string, array<int, In|string|Unique>>
     */
    public function rules(): array
    {
        $permission = $this->targetPermission();
        $currentName = $permission?->getAttribute('name');

        $nameRules = [
            'required',
            'string',
            'max:255',
            Rule::unique('permissions', 'name')->ignore($permission),
        ];

        // Canonical names are code contracts; keep the current name but reject any rename.
        if (is_string($currentName) && PermissionEnum::tryFrom($currentName) !== null) {
            $nameRules[] = Rule::in([$currentName]);
        }

        return [
            'name'        => $nameRules,
            'description' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.in' => __('general.canonical_name_immutable'),
        ];
    }

    public function payload(): PermissionPayload
    {
        return PermissionPayload::fromRequest($this);
    }

    /**
     * Resolve the route permission once, memoized for authorize() and rules().
     */
    private function targetPermission(): ?Model
    {
        if ($this->targetPermission instanceof Model) {
            return $this->targetPermission;
        }

        $permission = $this->route('permission');

        if (is_string($permission)) {
            /** @var class-string<Model> $permissionModel */
            $permissionModel = config()->string('permission.models.permission');
            $permission = $permissionModel::query()->findOrFail($permission);
        }

        return $this->targetPermission = $permission instanceof Model ? $permission : null;
    }
}
