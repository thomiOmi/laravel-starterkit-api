<?php

declare(strict_types=1);

use App\Http\Responses\SuccessResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;

covers(SuccessResponse::class);

describe('basic response structure', function (): void {
    it('returns basic data without title or detail', function (): void {
        $response = new SuccessResponse(data: ['id' => 1])->toResponse(new Request);

        expect($response->getStatusCode())->toBe(200)
            ->and(responseData($response))->toMatchArray([
                'status' => 200,
                'data'   => ['id' => 1],
            ]);
    });

    it('includes title and detail when provided', function (): void {
        $response = new SuccessResponse(
            data: ['id' => 1],
            title: 'Created',
            detail: 'Resource created successfully',
        )->toResponse(new Request);

        $data = responseData($response);
        expect($data)->toMatchArray(['title' => 'Created', 'detail' => 'Resource created successfully']);
    });

    it('returns no content for 204 status', function (): void {
        $response = new SuccessResponse(status: 204)->toResponse(new Request);

        expect($response->getStatusCode())->toBe(204)
            ->and($response->getContent())->toBe('');
    });

    it('returns no content for 205 status', function (): void {
        $response = new SuccessResponse(status: 205)->toResponse(new Request);

        expect($response->getStatusCode())->toBe(205)
            ->and($response->getContent())->toBe('');
    });
});

describe('pagination meta', function (): void {
    it('includes pagination meta for LengthAwarePaginator', function (): void {
        $items = [['id' => 1], ['id' => 2]];
        $paginator = new LengthAwarePaginator($items, 10, 2, 1);

        $response = new SuccessResponse(data: $paginator)->toResponse(new Request);
        $data = responseData($response);

        expect($data['data'])->toBe($items)
            ->and($data['meta'])->toMatchArray([
                'current_page' => 1,
                'last_page'    => 5,
                'per_page'     => 2,
                'total'        => 10,
                'has_more'     => true,
            ]);
    });

    it('includes pagination meta for simple Paginator', function (): void {
        $items = [['id' => 1], ['id' => 2]];
        $paginator = new Paginator($items, 2, 1);

        $response = new SuccessResponse(data: $paginator)->toResponse(new Request);
        $data = responseData($response);

        expect($data['data'])->toBe($items)
            ->and($data['meta'])->toMatchArray([
                'current_page' => 1,
                'per_page'     => 2,
                'has_more'     => false,
            ])->not->toHaveKey('last_page')->not->toHaveKey('total');
    });

    it('includes pagination meta for CursorPaginator', function (): void {
        $items = [['id' => 1]];
        $paginator = new CursorPaginator($items, 2);

        $response = new SuccessResponse(data: $paginator)->toResponse(new Request);
        $data = responseData($response);

        expect($data['data'])->toBe($items)
            ->and($data['meta'])->toMatchArray([
                'per_page' => 2,
                'has_more' => false,
            ])
            ->toHaveKeys(['next_cursor', 'prev_cursor']);
    });

    it('paginates with ResourceCollection containing paginator', function (): void {
        $items = [['id' => 1]];
        $paginator = new LengthAwarePaginator($items, 5, 1, 1);

        $resource = new class($paginator) extends ResourceCollection
        {
            /**
             * @return array<mixed>
             */
            public function toArray(Request $request): array
            {
                return ($this->collection ?? collect())->toArray();
            }
        };

        $response = new SuccessResponse(data: $resource)->toResponse(new Request);
        $data = responseData($response);

        expect($data['meta'])->toMatchArray(['current_page' => 1, 'total' => 5]);
    });
});

describe('extra features', function (): void {
    it('resolves data from ResourceCollection', function (): void {
        $resource = new class(collect([['id' => 1]])) extends ResourceCollection
        {
            /**
             * @return array<mixed>
             */
            public function toArray(Request $request): array
            {
                return ($this->collection ?? collect())->toArray();
            }
        };

        $response = new SuccessResponse(data: $resource)->toResponse(new Request);
        $data = responseData($response);

        expect($data['data'])->toBe([['id' => 1]]);
    });

    it('filters protected keys from extra data', function (): void {
        $extra = ['custom_key' => 'value', 'status' => 'should_not_override'];

        $response = new SuccessResponse(
            data: ['id' => 1],
            extra: $extra,
        )->toResponse(new Request);

        $data = responseData($response);
        expect($data)->toMatchArray(['custom_key' => 'value', 'status' => 200]);
    });

    it('merges custom headers', function (): void {
        $response = new SuccessResponse(
            data: ['id' => 1],
            headers: ['X-Custom' => 'test-value'],
        )->toResponse(new Request);

        expect($response->headers->get('X-Custom'))->toBe('test-value');
    });

    it('normalizes mixed header values', function (): void {
        $response = new SuccessResponse(
            data: ['id' => 1],
            headers: ['X-Int' => 42, 'X-Null' => null, 'X-List' => ['a', 'b']],
        )->toResponse(new Request);

        expect($response->headers->get('X-Int'))->toBe('42')
            ->and($response->headers->has('X-Null'))->toBeFalse()
            ->and($response->headers->all('X-List'))->toBe(['a', 'b']);
    });

    it('normalizes headers for no content responses', function (): void {
        $response = new SuccessResponse(
            status: 204,
            headers: ['X-Int' => 42, 'X-Null' => null],
        )->toResponse(new Request);

        expect($response->headers->get('X-Int'))->toBe('42')
            ->and($response->headers->has('X-Null'))->toBeFalse();
    });
});

describe('snapshots', function (): void {
    it('matches snapshot for basic response', function (): void {
        $response = new SuccessResponse(data: ['id' => 1])->toResponse(new Request);

        expect($response->getContent())->toMatchSnapshot();
    });

    it('matches snapshot for paginated response', function (): void {
        $items = [['id' => 1], ['id' => 2]];
        $paginator = new LengthAwarePaginator($items, 10, 2, 1);

        $response = new SuccessResponse(data: $paginator)->toResponse(new Request);

        expect($response->getContent())->toMatchSnapshot();
    });

    it('matches snapshot with title and detail', function (): void {
        $response = new SuccessResponse(
            data: ['id' => 1],
            title: 'Created',
            detail: 'Resource created successfully',
        )->toResponse(new Request);

        expect($response->getContent())->toMatchSnapshot();
    });
});
