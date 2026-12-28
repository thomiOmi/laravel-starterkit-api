<?php

declare(strict_types=1);

namespace Modules\IAM\Payloads\V1;

use Modules\IAM\Http\Requests\V1\PermissionRequest;

final readonly class PermissionPayload
{
    public function __construct(
        public string $name,
        public ?string $description = null,
    ) {}

    public static function fromRequest(PermissionRequest $request): self
    {
        $description = $request->safe()->input('description');

        return new self(
            name: $request->safe()->string('name')->trim()->toString(),
            description: is_string($description) ? trim($description) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name'        => $this->name,
            'guard_name'  => 'sanctum',
            'description' => $this->description,
        ];
    }
}
