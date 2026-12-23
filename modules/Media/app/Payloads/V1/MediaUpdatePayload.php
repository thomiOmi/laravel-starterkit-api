<?php

declare(strict_types=1);

namespace Modules\Media\Payloads\V1;

use Modules\Media\Http\Requests\V1\MediaUpdateRequest;

/**
 * Payload for a partial media update.
 *
 * Only the fields the caller actually sent are carried, including fields sent
 * as null: an explicit null clears a nullable column, while an absent field
 * leaves the stored value untouched.
 */
final readonly class MediaUpdatePayload
{
    /**
     * @param array<string, mixed>|null $customProperties
     * @param list<string>              $presentKeys      Fields present in the validated input.
     */
    public function __construct(
        public ?string $name = null,
        public ?array $customProperties = null,
        public ?int $orderColumn = null,
        public array $presentKeys = [],
    ) {}

    public static function fromRequest(MediaUpdateRequest $request): self
    {
        $data = $request->safe()->only(['name', 'custom_properties', 'order_column']);

        $customProperties = null;

        if (array_key_exists('custom_properties', $data) && is_array($data['custom_properties'])) {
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
            presentKeys: array_keys($data),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $changes = [];

        if (in_array('name', $this->presentKeys, true)) {
            $changes['name'] = $this->name;
        }

        if (in_array('custom_properties', $this->presentKeys, true)) {
            $changes['custom_properties'] = $this->customProperties;
        }

        if (in_array('order_column', $this->presentKeys, true)) {
            $changes['order_column'] = $this->orderColumn;
        }

        return $changes;
    }
}
