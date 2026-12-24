<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\BindsInverseRelationsInterface;
use haddowg\JsonApi\Resource\RendersRelationsTrait;
use haddowg\JsonApi\Resource\SerializerResolverAwareInterface;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Schema\Link\ResourceLinks;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApiBundle\Server\RelationsRegistry;
use haddowg\JsonApiBundle\Server\ServerName;

/**
 * Renders a type with no resource and the relations its provider declares.
 */
abstract class IrStandaloneSerializer implements SerializerInterface, SerializerResolverAwareInterface
{
    use RendersRelationsTrait;

    private ?SerializerResolverInterface $resolver = null;

    public function __construct(private readonly RelationsRegistry $relations) {}

    abstract protected function type(): string;

    public function setSerializerResolver(SerializerResolverInterface $resolver): void
    {
        $this->resolver = $resolver;
    }

    public function serializerResolver(): ?SerializerResolverInterface
    {
        return $this->resolver;
    }

    public function getType(mixed $object): string
    {
        return $this->type();
    }

    public function getId(mixed $object): string
    {
        return $object instanceof IrShow || $object instanceof IrCrate ? (string) $object->id : '';
    }

    public function getMeta(mixed $object, JsonApiRequestInterface $request): array
    {
        return [];
    }

    public function getLinks(mixed $object, JsonApiRequestInterface $request): ?ResourceLinks
    {
        return null;
    }

    public function getAttributes(mixed $object, JsonApiRequestInterface $request): array
    {
        return [];
    }

    public function getDefaultIncludedRelationships(mixed $object): array
    {
        return [];
    }

    public function getRelationships(mixed $object, JsonApiRequestInterface $request): array
    {
        if (!$this->resolver instanceof BindsInverseRelationsInterface) {
            return [];
        }

        $relations = $this->relations->relationsFor($this->type(), ServerName::of($this->resolver)) ?? [];

        return self::relationshipCallables($this->resolver->bindRelations($this->type(), $relations), $this->resolver);
    }
}
