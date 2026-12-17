<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Http;

use App\Catalog\Application\Command\CreateCategory;
use App\Catalog\Application\Command\RenameCategory;
use App\Catalog\Application\Query\ListCategories;
use App\Catalog\Domain\Exception\CategoryNotFound;
use App\Catalog\Domain\Exception\InvalidCategory;
use App\Catalog\Domain\Exception\SlugAlreadyTaken;
use App\Catalog\Domain\Model\Category;
use App\Catalog\Domain\Model\CategoryId;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Reading the catalogue is public; shaping it is not.
 *
 * Split across two files on purpose. security.yaml opens GET under
 * /api/catalog, because that is a statement about the whole context and
 * access_control is what answers before routing. Which role may write sits
 * here, on the route, because "only a curator adds a category" is a fact
 * about this endpoint and belongs where someone reading it will see it.
 */
#[AsController]
final readonly class CategoryController
{
    /**
     * Two buses, named. The query bus is not the default one, so unlike the
     * command bus it does need its target spelled out.
     */
    public function __construct(
        private MessageBusInterface $commandBus,
        #[Target('query.bus')]
        private MessageBusInterface $queryBus,
    ) {}

    #[Route('/api/catalog/categories', name: 'catalog_list_categories', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $envelope = $this->queryBus->dispatch(new ListCategories());
        $handled = $envelope->last(HandledStamp::class);

        if (!$handled instanceof StampInterface) {
            throw new LogicException('ListCategories must be handled by exactly one handler.');
        }

        $categories = $handled->getResult();

        if (!\is_array($categories)) {
            throw new LogicException('ListCategories must return a list of categories.');
        }

        $json = [];
        foreach ($categories as $category) {
            if (!$category instanceof Category) {
                throw new LogicException('ListCategories must return Category objects.');
            }

            $json[] = $this->asJson($category);
        }

        return new JsonResponse(['categories' => $json]);
    }

    #[Route('/api/catalog/categories', name: 'catalog_create_category', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function create(Request $request): JsonResponse
    {
        /** @var array{name?: mixed, parentId?: mixed, slug?: mixed} $payload */
        $payload = $request->toArray();

        try {
            $envelope = $this->commandBus->dispatch(new CreateCategory(
                $this->string($payload, 'name'),
                $this->string($payload, 'parentId'),
                $this->string($payload, 'slug'),
            ));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        $handled = $envelope->last(HandledStamp::class);
        $id = $handled?->getResult();

        if (!$id instanceof CategoryId) {
            throw new LogicException('CreateCategory must be handled by exactly one handler returning a CategoryId.');
        }

        return new JsonResponse(['id' => $id->value], Response::HTTP_CREATED);
    }

    #[Route('/api/catalog/categories/{id}', name: 'catalog_rename_category', methods: ['PATCH'])]
    #[IsGranted('ROLE_ADMIN')]
    public function rename(string $id, Request $request): JsonResponse
    {
        /** @var array{name?: mixed} $payload */
        $payload = $request->toArray();

        try {
            $this->commandBus->dispatch(new RenameCategory($id, $this->string($payload, 'name')));
        } catch (HandlerFailedException $e) {
            return $this->translate($e);
        }

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @return array{id: string, parentId: ?string, name: string, slug: string, depth: int}
     */
    private function asJson(Category $category): array
    {
        return [
            'id' => $category->id()->value,
            'parentId' => $category->parentId()?->value,
            'name' => $category->name()->value,
            'slug' => $category->slug()->value,
            'depth' => $category->depth(),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function string(array $payload, string $key): string
    {
        return \is_string($payload[$key] ?? null) ? $payload[$key] : '';
    }

    private function translate(HandlerFailedException $exception): JsonResponse
    {
        $cause = $exception->getPrevious() ?? $exception;

        return match (true) {
            $cause instanceof CategoryNotFound => $this->problem(
                Response::HTTP_NOT_FOUND,
                'No such category',
                $cause->getMessage(),
            ),
            // Named out loud, unlike the registration conflict in Identity: a
            // catalogue is public, and which slugs are taken is not a secret.
            $cause instanceof SlugAlreadyTaken => $this->problem(
                Response::HTTP_CONFLICT,
                'Slug already in use',
                $cause->getMessage(),
            ),
            $cause instanceof InvalidCategory, $cause instanceof InvalidArgumentException => $this->problem(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'Invalid input',
                $cause->getMessage(),
            ),
            default => throw $exception,
        };
    }

    /**
     * RFC 9457 Problem Details, same shape as every other error this API
     * returns.
     */
    private function problem(int $status, string $title, string $detail): JsonResponse
    {
        return new JsonResponse(
            ['type' => 'about:blank', 'title' => $title, 'status' => $status, 'detail' => $detail],
            $status,
            ['Content-Type' => 'application/problem+json'],
        );
    }
}
