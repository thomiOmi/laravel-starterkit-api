<?php

declare(strict_types=1);

namespace Modules\IAM\Payloads\V1;

use Modules\IAM\Http\Requests\V1\RoleRequest;

/**
 * Payload for Role data.
 */
final readonly class RolePayload
{
    /**
     * Create a new RolePayload instance.
     *
     * @param string                  $name        The role name.
     * @param array<int, string>|null $permissions The full permission list, or null when the key is absent.
     * @param string|null             $description The role description.
     */
    public function __construct(
        public string $name,
        public ?array $permissions = null,
        public ?string $description = null,
    ) {}

    /**
     * Create a RolePayload instance from a request.
     *
     * @param RoleRequest $request The incoming request.
     *
     * @return self The created Payload instance.
     */
    public static function fromRequest(RoleRequest $request): self
    {
        return new self(
            name: $request->safe()->string('name')->trim()->toString(),
            // Null when absent (leave permissions untouched) and the parsed
            // list when present, so an explicit empty list can clear them.
            // The rules only accept strings, the filter narrows the mixed
            // validated input for the typed constructor.
            permissions: $request->safe()->has('permissions')
                ? array_values(array_filter($request->safe()->array('permissions'), is_string(...)))
                : null,
            description: $request->safe()->string('description')->trim()->toString() ?: null,
        );
    }

    /**
     * Convert the payload to an array for Eloquent.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name'        => $this->name,
            'description' => $this->description,
            'guard_name'  => 'sanctum',
        ];
    }
}
