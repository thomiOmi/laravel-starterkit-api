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
use Modules\IAM\Models\Permission;
use Modules\IAM\Payloads\V1\PermissionPayload;

final class PermissionRequest extends FormRequest
{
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

        $permissionId = $this->route('permission');

        if (is_string($permissionId)) {
            /** @var class-string<Model> $permissionModel */
            $permissionModel = config()->string('permission.models.permission');
            /** @var Model $permission */
            $permission = $permissionModel::query()->findOrFail($permissionId);

            return $user->can('update', $permission);
        }

        if ($permissionId instanceof Model) {
            return $user->can('update', $permissionId);
        }

        return $user->can(PermissionEnum::PermissionEdit->value);
    }

    /**
     * @return array<string, array<int, In|string|Unique>>
     */
    public function rules(): array
    {
        $permissionId = $this->route('permission');
        $currentName = null;

        if ($permissionId instanceof Model) {
            /** @var Permission $permission */
            $permission = $permissionId;
            $currentName = $permission->name;
        } elseif (is_string($permissionId)) {
            /** @var class-string<Model> $permissionModel */
            $permissionModel = config()->string('permission.models.permission');
            /** @var Permission|null $permission */
            $permission = $permissionModel::query()->find($permissionId);
            $currentName = $permission?->name;
        }

        $nameRules = [
            'required',
            'string',
            'max:255',
            Rule::unique('permissions', 'name')->ignore($permissionId),
        ];

        // Canonical names are code contracts; keep the current name but reject any rename.
        if (is_string($currentName) && PermissionEnum::tryFrom($currentName) !== null) {
            $nameRules[] = Rule::in([$currentName]);
        }

        return ['name' => $nameRules];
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
}
