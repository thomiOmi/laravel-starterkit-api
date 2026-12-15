<?php

declare(strict_types=1);

namespace Modules\Media\Payloads\V1;

use Modules\Media\Http\Requests\V1\MediaUpdateRequest;

/**
 * Payload for a partial media update.
 *
 * Only the fields the caller actually sent are carried; absent fields
 * leave the stored value untouched.
 */
final readonly class MediaUpdatePayload
{
    /**
     * @param  array<string, mixed>|null  $customProperties
     */
    public function __construct(
        public ?string $name = null,
        public ?array $customProperties = null,
        public ?int $orderColumn = null,
    ) {}

    public static function fromRequest(MediaUpdateRequest $request): self
    {
        $data = $request->safe()->only(['name', 'custom_properties', 'order_column']);

        $customProperties = null;

        if (isset($data['custom_properties']) && is_array($data['custom_properties'])) {
            $customProperties = [];

            foreach ($data['custom_properties'] as $key => $value) {
                if (is_string($key)) {
                    $customProperties[$key] = $value;
                }
            }
        }

        return new self(
            name: isset($data['name']) && is_string($data['name']) ? $data['name'] : null,
            customProperties: $customProperties,
            orderColumn: isset($data['order_column']) && is_numeric($data['order_column']) ? (int) $data['order_column'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'name' => $this->name,
            'custom_properties' => $this->customProperties,
            'order_column' => $this->orderColumn,
        ], fn (mixed $value): bool => $value !== null);
    }
}
