<?php

declare(strict_types=1);

namespace Modules\IAM\Http\Requests\V1;

use App\Contracts\Identity;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\Unique;
use Modules\IAM\Payloads\V1\RolePayload;

/**
 * Role Request
 *
 * The request parameters for creating or updating a role.
 */
final class RoleRequest extends FormRequest
{
    /** The route role, resolved once for both authorize() and rules(). */
    private ?Model $targetRole = null;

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
            /** @var class-string<Model> $roleModel */
            $roleModel = config()->string('permission.models.role');

            return $user->can('create', $roleModel);
        }

        $role = $this->targetRole();

        if ($role instanceof Model) {
            return $user->can('update', $role);
        }

        return $user->can(PermissionEnum::RoleEdit->value);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, In|string|Unique>> The validation rules.
     */
    public function rules(): array
    {
        $role = $this->targetRole();
        $currentName = $role?->getAttribute('name');

        $nameRules = [
            'required',
            'string',
            'max:255',
            Rule::unique('roles', 'name')->ignore($role),
        ];

        // Canonical names are code contracts; keep the current name but reject any rename.
        if (is_string($currentName) && RoleEnum::tryFrom($currentName) !== null) {
            $nameRules[] = Rule::in([$currentName]);
        }

        return [
            'name'          => $nameRules,
            'permissions'   => ['nullable', 'array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
            'description'   => ['nullable', 'string', 'max:1000'],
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

    /**
     * Get the payload for the request.
     */
    public function payload(): RolePayload
    {
        return RolePayload::fromRequest($this);
    }

    /**
     * Resolve the route role once, memoized for authorize() and rules().
     */
    private function targetRole(): ?Model
    {
        if ($this->targetRole instanceof Model) {
            return $this->targetRole;
        }

        $role = $this->route('role');

        if (is_string($role)) {
            /** @var class-string<Model> $roleModel */
            $roleModel = config()->string('permission.models.role');
            $role = $roleModel::query()->findOrFail($role);
        }

        return $this->targetRole = $role instanceof Model ? $role : null;
    }
}
