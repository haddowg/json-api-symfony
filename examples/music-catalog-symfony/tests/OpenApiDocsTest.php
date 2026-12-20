<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Examples\MusicCatalog\Tests;

use haddowg\JsonApiBundle\Examples\MusicCatalog\DataFixtures\SeedManifest;
use haddowg\JsonApiBundle\OpenApi\DocumentFactory;
use haddowg\JsonApiBundle\OpenApi\Metadata\MetadataSource;
use haddowg\JsonApiBundle\Testing\SchemaConformanceTrait;
use haddowg\JsonApiBundle\Testing\SchemaDocumentKind;
use haddowg\JsonApiBundle\Tests\Functional\Support\SchemaReachability;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The example app's OpenAPI witness: the `json_api.openapi` config
 * (`config/packages/json_api.yaml`) plus the `jsonapi_openapi` route import make the
 * catalogue self-describing. This suite proves the document **serves** with the
 * configured surface — the info block, the `Catalog`/`Library` tags, the `bearer`
 * security scheme, and the reusable, *described* `AlbumStatus` enum component — and,
 * via {@see SchemaConformanceTrait}, that the generated schemas actually **describe the
 * real catalogue responses** (the round-trip guarantee).
 *
 * `expose_in_prod: true` in the example config registers the docs routes even though
 * the kernel boots `debug=false`, so `GET /docs.json` resolves here.
 */
#[Group('spec:openapi')]
final class OpenApiDocsTest extends MusicCatalogKernelTestCase
{
    use SchemaConformanceTrait;

    #[Test]
    public function theDocumentServesWithTheConfiguredInfoAndComponents(): void
    {
        $response = $this->handle('/docs.json');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));

        $document = $this->decode($response);

        // The info block from config.
        self::assertSame('3.1.0', $document['openapi'] ?? null);
        $info = $this->nested($document, 'info');
        self::assertSame('Music Catalog API', $info['title'] ?? null);
        self::assertSame('1.0.0', $info['version'] ?? null);

        // The configured tag definitions, in config order.
        $tagNames = \array_column($this->nested($document, 'tags'), 'name');
        self::assertContains('Catalog', $tagNames);
        self::assertContains('Library', $tagNames);

        // The bearer security scheme matching the example firewall.
        self::assertArrayHasKey('bearer', $this->nested($document, 'components', 'securitySchemes'));

        // The backed-enum `AlbumStatus` is hoisted into a reusable named component
        // carrying its three described cases.
        $albumStatus = $this->nested($document, 'components', 'schemas', 'AlbumStatus');
        self::assertSame(['upcoming', 'released', 'withdrawn'], $albumStatus['enum'] ?? null);
    }

    #[Test]
    public function theAlbumOperationsCarryTheCatalogTagAndASecuredOperationCarriesSecurity(): void
    {
        $document = $this->decode($this->handle('/docs.json'));

        // The albums operations group under the explicit Catalog tag.
        self::assertContains('Catalog', $this->nested($document, 'paths', '/albums', 'get', 'tags'));

        // PlaylistResource::securityDelete gates DELETE /playlists/{id}, so that op
        // carries a security requirement.
        self::assertArrayHasKey('security', $this->nested($document, 'paths', '/playlists/{id}', 'delete'));
    }

    #[Test]
    public function aSingleAlbumResponseMatchesItsGeneratedSchema(): void
    {
        // /albums/1 default-includes its artist, so this is a compound document — the
        // generated single-document envelope describes the `included` member too.
        $response = $this->handle('/albums/1');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $this->assertResponseMatchesGeneratedSchema($response, 'albums', SchemaDocumentKind::Single);
    }

    #[Test]
    public function theAlbumCollectionAndRelationshipResponsesMatchTheirGeneratedSchemas(): void
    {
        $this->assertResponseMatchesGeneratedSchema($this->handle('/albums'), 'albums', SchemaDocumentKind::Collection);
        $this->assertResponseMatchesGeneratedSchema($this->handle('/albums/1/artist'), 'albums', SchemaDocumentKind::Related, 'artist');
        $this->assertResponseMatchesGeneratedSchema($this->handle('/albums/1/relationships/tracks'), 'albums', SchemaDocumentKind::Relationship, 'tracks');
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    public function aPivotRelationsResponsesMatchTheirGeneratedSchemas(): void
    {
        // Each linkage member's `meta.pivot` must carry every field the read pivot
        // component requires, `null` where the join row holds none.
        $id = SeedManifest::OWNED_PLAYLIST_ID;

        $relationship = $this->handle('/playlists/' . $id . '/relationships/orderedTracks');
        self::assertSame(200, $relationship->getStatusCode(), (string) $relationship->getContent());
        self::assertStringContainsString('"pivot"', (string) $relationship->getContent());
        $this->assertResponseMatchesGeneratedSchema($relationship, 'playlists', SchemaDocumentKind::Relationship, 'orderedTracks');

        $compound = $this->handle('/playlists/' . $id . '?include=orderedTracks');
        self::assertSame(200, $compound->getStatusCode(), (string) $compound->getContent());
        self::assertStringContainsString('"pivot"', (string) $compound->getContent());
        $this->assertResponseMatchesGeneratedSchema($compound, 'playlists', SchemaDocumentKind::Single);
    }

    #[Test]
    public function theCompositeAttributeTypesProjectTheirCompositeSchemas(): void
    {
        // The `releases` showcase carries all three composite kinds; each projects
        // its combinator keyword into the generated attribute schema.
        $document = $this->decode($this->handle('/docs.json'));
        $attributes = $this->nested($document, 'components', 'schemas', 'ReleasesAttributes', 'properties');

        // OneOf → `oneOf` + `discriminator`, each branch carrying the
        // discriminator as a `const` (plus a null branch — the field is nullable).
        $format = $this->nested($attributes, 'format');
        self::assertSame('medium', $this->nested($format, 'discriminator')['propertyName'] ?? null);
        $branches = $this->nested($format, 'oneOf');
        self::assertCount(4, $branches);
        $media = [];
        foreach ($branches as $branch) {
            self::assertIsArray($branch);
            $properties = $branch['properties'] ?? null;
            if (!\is_array($properties)) {
                continue; // the null branch — the field is nullable
            }
            $medium = $properties['medium'] ?? null;
            self::assertIsArray($medium);
            $media[] = $medium['const'] ?? null;
        }
        self::assertSame(['vinyl', 'cd', 'digital'], $media);

        // Obj → a typed nested object schema.
        $packaging = $this->nested($attributes, 'packaging');
        self::assertSame(['object', 'null'], $packaging['type'] ?? null);
        self::assertSame(40, $this->nested($packaging, 'properties', 'material')['maxLength'] ?? null);

        // Shape → the combinator contributed to the field's schema; both fields
        // are nullable, so each combinator also admits null explicitly (an
        // anyOf gains a null branch, an allOf hoists into anyOf: [null, {allOf}]).
        $availabilityBranches = $this->nested($attributes, 'availability', 'anyOf');
        self::assertCount(3, $availabilityBranches);
        self::assertContains(['type' => 'null'], $availabilityBranches);

        $dimensions = $this->nested($attributes, 'dimensions');
        self::assertArrayNotHasKey('allOf', $dimensions);
        $dimensionsBranches = $this->nested($dimensions, 'anyOf');
        self::assertCount(2, $dimensionsBranches);
        self::assertSame(['type' => 'null'], $dimensionsBranches[0] ?? null);
        self::assertCount(2, $this->nested($dimensions, 'anyOf', '1', 'allOf'));

        // On create, each OneOf branch requires its discriminator.
        $createBranches = $this->nested($document, 'components', 'schemas', 'ReleasesCreateAttributes', 'properties', 'format', 'oneOf');
        $vinyl = $createBranches[0] ?? null;
        self::assertIsArray($vinyl);
        $required = $vinyl['required'] ?? null;
        self::assertIsArray($required);
        self::assertContains('medium', $required);
        self::assertContains('rpm', $required);
    }

    #[Test]
    public function aReleaseResponseMatchesItsGeneratedSchema(): void
    {
        // The seeded vinyl release, with its album included — the composite values
        // served from their json columns validate against the projected composite
        // schemas (oneOf variant, typed object, Shape'd maps).
        $response = $this->handle('/releases/1?include=album');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $this->assertResponseMatchesGeneratedSchema($response, 'releases', SchemaDocumentKind::Single);
        $this->assertResponseMatchesGeneratedSchema($this->handle('/releases'), 'releases', SchemaDocumentKind::Collection);
    }

    #[Test]
    #[Group('spec:inclusion-of-related-resources')]
    public function theDefaultServerPrunesIncludePathsToTypesItCannotSerialize(): void
    {
        // `playlists.owner` targets the `users` type, which is admin-only
        // (`server: 'admin'`). On the default server `users` is unserializable, so
        // `?include=owner` could hydrate nothing — the projection prunes it,
        // while include paths to default-serializable types remain.
        $document = $this->decode($this->handle('/docs.json'));
        $include = $this->parameterNamed($this->nested($document, 'paths', '/playlists', 'get', 'parameters'), 'include');
        $enum = $this->nested($include, 'schema', 'items', 'enum');

        self::assertNotContains('owner', $enum, 'include=owner reaches the admin-only users type and must be pruned on the default server');
        self::assertContains('tracks', $enum);
    }

    #[Test]
    public function theOwnerOfAPlaylistIsWrittenOnlyOnTheAdminServer(): void
    {
        // A default-server client cannot name a `users` resource, so `owner` is read-only
        // there and every write of it leaves the document. The admin server serves the
        // type through PlaylistAdminResource, which keeps it writable.
        $default = $this->decode($this->handle('/docs.json'));
        $admin = $this->decode($this->handle('/admin/docs.json'));

        self::assertArrayHasKey('get', $this->nested($default, 'paths', '/playlists/{id}/relationships/owner'));
        self::assertArrayNotHasKey('patch', $this->nested($default, 'paths', '/playlists/{id}/relationships/owner'));
        self::assertArrayHasKey('patch', $this->nested($admin, 'paths', '/playlists/{id}/relationships/owner'));

        foreach (['PlaylistsCreateRequest', 'PlaylistsUpdateRequest'] as $request) {
            $relationships = $this->nested($default, 'components', 'schemas', $request, 'properties', 'data', 'properties', 'relationships', 'properties');
            self::assertArrayNotHasKey('owner', $relationships, $request);
            self::assertArrayHasKey('publicOwner', $relationships, $request);
            self::assertArrayHasKey('owner', $this->nested($admin, 'components', 'schemas', $request, 'properties', 'data', 'properties', 'relationships', 'properties'), $request);
        }
        self::assertArrayHasKey('owner', $this->nested($default, 'components', 'schemas', 'PlaylistsResource', 'properties', 'relationships', 'properties'));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function theConvenienceFiltersProjectTheirParametersAndDescriptions(): void
    {
        $document = $this->decode($this->handle('/docs.json'));
        $parameters = $this->nested($document, 'paths', '/albums', 'get', 'parameters');

        // A Contains filter surfaces its strategy description on a plain string schema.
        $title = $this->parameterNamed($parameters, 'filter[title]');
        self::assertSame('Matches values containing the given substring.', $title['description'] ?? null);

        // A Range filter is a deepObject parameter with a {min, max} object value schema.
        $rating = $this->parameterNamed($parameters, 'filter[rating]');
        self::assertSame('deepObject', $rating['style'] ?? null);
        self::assertTrue($rating['explode'] ?? null);
        self::assertSame(
            'Matches values within the given inclusive numeric range.',
            $rating['description'] ?? null,
        );
        $ratingSchema = $this->nested($rating, 'schema');
        self::assertSame('object', $ratingSchema['type'] ?? null);
        self::assertArrayHasKey('min', $this->nested($ratingSchema, 'properties'));
        self::assertArrayHasKey('max', $this->nested($ratingSchema, 'properties'));

        // A DateRange filter is a deepObject whose bounds are string/date-time.
        $releasedAt = $this->parameterNamed($parameters, 'filter[releasedAt]');
        self::assertSame('deepObject', $releasedAt['style'] ?? null);
        self::assertTrue($releasedAt['explode'] ?? null);
        $minBound = $this->nested($releasedAt, 'schema', 'properties', 'min');
        self::assertSame('date-time', $minBound['format'] ?? null);
    }

    #[Test]
    #[Group('spec:fetching-sorting')]
    public function aPivotRelationAdvertisesItsAutoDerivedPivotSortTokens(): void
    {
        $document = $this->decode($this->handle('/docs.json'));

        // orderedTracks is a belongsToMany with `position`/`weight` pivot fields. The
        // auto-derived pivot sort vocabulary (honoured at runtime via the pivot-aware
        // provider) is advertised on BOTH the related and relationship endpoints, just as
        // the author-declared pivot FILTERS are.
        foreach (['/playlists/{id}/orderedTracks', '/playlists/{id}/relationships/orderedTracks'] as $path) {
            $parameters = $this->nested($document, 'paths', $path, 'get', 'parameters');
            $enum = $this->nested($this->parameterNamed($parameters, 'sort'), 'schema', 'items')['enum'] ?? [];
            self::assertIsArray($enum);
            self::assertContains('position', $enum, $path);
            self::assertContains('weight', $enum, $path);
        }
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    public function aPivotRelationTypesItsLinkageMetaPivot(): void
    {
        $document = $this->decode($this->handle('/docs.json'));

        // orderedTracks (belongsToMany → tracks) renders its `position`/`weight`/`addedAt`
        // pivot fields under each linkage identifier's `meta.pivot` at runtime. The
        // response linkage (the embedded relationship object and the relationship
        // document) types it through the `PlaylistsOrderedTracksPivot` read component,
        // which requires every field it renders; the write bodies reach the
        // `PlaylistsOrderedTracksWritePivot` request component, which leaves out the
        // read-only `addedAt`. The linkage is an `allOf` of the related identifier `$ref`
        // plus the typed `meta.pivot`.
        $components = [
            'PlaylistsOrderedTracksRelationship' => 'PlaylistsOrderedTracksPivot',
            'PlaylistsOrderedTracksRelationshipDocument' => 'PlaylistsOrderedTracksPivot',
            'PlaylistsOrderedTracksWriteRelationship' => 'PlaylistsOrderedTracksWritePivot',
        ];
        foreach ($components as $component => $pivotComponent) {
            $identifier = $this->nested($document, 'components', 'schemas', $component, 'properties', 'data', 'items');
            self::assertArrayHasKey('allOf', $identifier, $component);

            $base = $this->nested($identifier, 'allOf', '0');
            self::assertSame('#/components/schemas/TracksResourceIdentifier', $base['$ref'] ?? null, $component);

            $pivotRef = $this->nested($identifier, 'allOf', '1', 'properties', 'meta', 'properties', 'pivot');
            self::assertSame('#/components/schemas/' . $pivotComponent, $pivotRef['$ref'] ?? null, $component);
        }

        $read = $this->nested($document, 'components', 'schemas', 'PlaylistsOrderedTracksPivot');
        $props = $this->nested($read, 'properties');
        self::assertSame(['addedAt', 'position', 'weight'], $this->sorted(\array_keys($props)));
        self::assertSame(['addedAt', 'position', 'weight'], $this->sorted($this->nested($read, 'required')));

        $addedAt = $this->nested($props, 'addedAt');
        self::assertContains('string', (array) ($addedAt['type'] ?? null));
        self::assertSame('date-time', $addedAt['format'] ?? null);

        $write = $this->nested($document, 'components', 'schemas', 'PlaylistsOrderedTracksWritePivot');
        self::assertSame(['position', 'weight'], $this->sorted(\array_keys($this->nested($write, 'properties'))));
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return list<mixed>
     */
    private function sorted(array $values): array
    {
        $values = \array_values($values);
        \sort($values);

        return $values;
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function theCursorPaginatedUsersCollectionProjectsTheKeysetPageVocabulary(): void
    {
        // `UserResource::pagination()` pins a CursorPaginator — the catalogue's sole
        // cursor (keyset) witness — so the `users` primary collection's single `page`
        // deepObject parameter carries the keyset object schema: the opaque
        // `page[after]`/`page[before]` cursor tokens plus `page[size]`, and NOT the
        // `number` of the page-based default. `users` is admin-only, so this rides the
        // `admin` server's document; the path keys are unprefixed (the `/admin` mount
        // lives in the server URL).
        $document = $this->decode($this->handle('/admin/docs.json'));

        $userParams = $this->nested($document, 'paths', '/users', 'get', 'parameters');
        $userNames = \array_column($userParams, 'name');
        self::assertContains('page', $userNames);
        $userPageIndex = (string) (int) \array_search('page', $userNames, true);
        self::assertSame(
            ['after', 'before', 'size'],
            \array_keys($this->nested($userParams, $userPageIndex, 'schema', 'properties')),
        );

        // The cursor projection is PER-RESOURCE, not server-wide: `albums` is shared onto
        // the admin server too and keeps the page-based `number`/`size` keys on the SAME
        // document, so switching `users` to cursor left every other collection untouched.
        $albumParams = $this->nested($document, 'paths', '/albums', 'get', 'parameters');
        $albumPageIndex = (string) (int) \array_search('page', \array_column($albumParams, 'name'), true);
        self::assertSame(
            ['number', 'size'],
            \array_keys($this->nested($albumParams, $albumPageIndex, 'schema', 'properties')),
        );
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function theTracksCollectionProjectsItsPaginationMenuAsAOneOf(): void
    {
        // `TrackResource::pagination()` is a page/cursor/offset MultiPaginator, so the
        // `page` parameter is a `oneOf` with one closed branch per strategy, each with a
        // `kind` const, discriminated on `kind`.
        $document = $this->decode($this->handle('/docs.json'));

        $params = $this->nested($document, 'paths', '/tracks', 'get', 'parameters');
        $pageIndex = (string) (int) \array_search('page', \array_column($params, 'name'), true);
        $schema = $this->nested($params, $pageIndex, 'schema');

        self::assertSame(['propertyName' => 'kind'], $schema['discriminator'] ?? null);
        $branches = $this->nested($schema, 'oneOf');
        $shapes = [];
        foreach ($branches as $index => $branch) {
            $properties = $this->nested($branches, (string) $index, 'properties');
            self::assertFalse($this->nested($branches, (string) $index)['additionalProperties'] ?? null);
            $kind = $this->nested($properties, 'kind')['const'] ?? null;
            self::assertIsString($kind);
            $shapes[$kind] = \array_keys($properties);
        }
        self::assertSame([
            'page' => ['number', 'size', 'kind'],
            'cursor' => ['after', 'before', 'size', 'kind'],
            'offset' => ['offset', 'limit', 'kind'],
        ], $shapes);

        // The menu belongs to `tracks` alone: `albums` keeps the plain page object.
        $albumParams = $this->nested($document, 'paths', '/albums', 'get', 'parameters');
        $albumPageIndex = (string) (int) \array_search('page', \array_column($albumParams, 'name'), true);
        self::assertArrayNotHasKey('oneOf', $this->nested($albumParams, $albumPageIndex, 'schema'));
    }

    #[Test]
    #[Group('spec:openapi')]
    public function theJsonSchemasServeAsAnAggregateKeyedByType(): void
    {
        $response = $this->handle('/schemas.json');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));

        // The aggregate is the per-type standalone JSON Schema 2020-12 documents keyed by
        // JSON:API type — a single fetch the client codegen consumes for its validation
        // seam. Each is self-contained: a `$id` and a `type` const.
        $aggregate = $this->decode($response);
        foreach (['albums', 'tracks', 'playlists'] as $type) {
            $schema = $this->nested($aggregate, $type);
            self::assertSame('urn:jsonapi:schema:' . $type, $schema['$id'] ?? null, $type);
            self::assertSame($type, $this->nested($schema, 'properties', 'type')['const'] ?? null, $type);
        }
    }

    #[Test]
    public function aRequireClientIdTypeMarksTheCreateIdRequired(): void
    {
        $document = $this->decode($this->handle('/docs.json'));

        // genres declares Id::make()->requireClientId(): the create body makes `data.id`
        // present AND required (a create without it is a 403 at runtime), so a client
        // generated against the document sends the id the runtime demands.
        $data = $this->nested($document, 'components', 'schemas', 'GenresCreateRequest', 'properties', 'data');
        self::assertSame('string', $this->nested($data, 'properties', 'id')['type'] ?? null);
        self::assertContains('id', $this->nested($data, 'required'));
    }

    #[Test]
    public function aPublicSecurityBooleanOverridesTheDocumentDefault(): void
    {
        $document = $this->decode($this->handle('/docs.json'));

        // ArtistResource declares `securityRead: false` + `securityList: false`: BOTH
        // reads are documented PUBLIC — an operation-level `security: []` overriding the
        // document-level `bearer` default, and NO 401.
        $read = $this->nested($document, 'paths', '/artists/{id}', 'get');
        self::assertSame([], $read['security'] ?? null, 'a public single read carries security: [] (no auth)');
        self::assertArrayNotHasKey('401', $this->nested($read, 'responses'));

        $list = $this->nested($document, 'paths', '/artists', 'get');
        self::assertSame([], $list['security'] ?? null, 'a public collection read carries security: [] (no auth)');
        self::assertArrayNotHasKey('401', $this->nested($list, 'responses'));

        // A write on the same type carries no public override, so it INHERITS the
        // document-level bearer default and advertises 401 (Tier 1) — the contrast that
        // shows the reads were deliberately opted out.
        $create = $this->nested($document, 'paths', '/artists', 'post');
        self::assertArrayNotHasKey('security', $create, 'a write has no per-op override — it inherits the document default');
        self::assertArrayHasKey('401', $this->nested($create, 'responses'));
    }

    #[Test]
    public function theUiViewerServes(): void
    {
        $response = $this->handle('/docs');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('swagger', \strtolower((string) $response->getContent()));
    }

    #[Test]
    public function aServerFilledReadAttributeIsNonNullOnlyWhenGuaranteed(): void
    {
        $schemas = $this->nested($this->decode($this->handle('/docs.json')), 'components', 'schemas');

        // Stamped or defaulted by the server, and marked guaranteed().
        self::assertSame('string', $this->nested($schemas, 'PlaylistsAttributes', 'properties', 'slug')['type'] ?? null);
        self::assertSame('string', $this->nested($schemas, 'ExportJobsAttributes', 'properties', 'state')['type'] ?? null);
        self::assertSame('string', $this->nested($schemas, 'CatalogExportsAttributes', 'properties', 'status')['type'] ?? null);
        self::assertSame('boolean', $this->nested($schemas, 'AlbumsAttributes', 'properties', 'explicit')['type'] ?? null);

        // Every create must supply it, but only guaranteed() keeps null out of the read.
        self::assertSame('integer', $this->nested($schemas, 'TracksAttributes', 'properties', 'trackNumber')['type'] ?? null);

        // Read-only but only seeded, so an album created over the API can lack it.
        $catalogueNumber = $this->nested($schemas, 'AlbumsAttributes', 'properties', 'releaseInfo', 'properties', 'catalogueNumber');
        self::assertSame(['string', 'null'], $catalogueNumber['type'] ?? null);
    }

    #[Test]
    public function theOperationsCarryWorkedExamplesBuiltFromTheFieldExamples(): void
    {
        $document = $this->decode($this->handle('/docs.json'));
        $mediaType = 'application/vnd.api+json';

        $album = $this->nested($document, 'paths', '/albums/{id}', 'get', 'responses', '200', 'content', $mediaType, 'example');
        self::assertSame('Abbey Road', $this->nested($album, 'data', 'attributes')['title'] ?? null);
        $this->assertResponseMatchesGeneratedSchema((string) \json_encode($album), 'albums', SchemaDocumentKind::Single);

        // The summary action's meta document is spelled out on its attribute.
        self::assertSame(
            ['meta' => ['albums' => ['published' => 12, 'unpublished' => 3, 'total' => 15]]],
            $this->nested($document, 'paths', '/albums/-actions/summary', 'post', 'responses', '200', 'content', $mediaType, 'example'),
        );

        // `playlists.owner` links to `users`, which the default server does not register,
        // so its linkage takes the id the relation declares with exampleId(). The default
        // server serves it read-only, so only the admin server documents its write.
        self::assertSame(
            ['type' => 'users', 'id' => '1'],
            $this->nested($document, 'paths', '/playlists/{id}/relationships/owner', 'get', 'responses', '200', 'content', $mediaType, 'example', 'data'),
        );
        self::assertSame(
            ['type' => 'users', 'id' => '1'],
            $this->nested($this->decode($this->handle('/admin/docs.json')), 'paths', '/playlists/{id}/relationships/owner', 'patch', 'requestBody', 'content', $mediaType, 'example', 'data'),
        );

        // The standalone serializers switch theirs off.
        self::assertArrayNotHasKey('example', $this->nested($document, 'paths', '/charts', 'get', 'responses', '200', 'content', $mediaType));
    }

    #[Test]
    public function aRelationsWriteDescriptionFollowsTheGeneratedSentenceOfItsWrites(): void
    {
        // `tracks.playlists` declares one description for readers and another for writers.
        foreach (['/docs.json', '/admin/docs.json'] as $url) {
            $document = $this->decode($this->handle($url));
            $relationship = $this->nested($document, 'paths', '/tracks/{id}/relationships/playlists');

            self::assertSame('The playlists this track is on.', $this->nested($relationship, 'get')['description'] ?? null, $url);
            self::assertSame(
                'Adds the supplied members to the `playlists` relationship of a track. A track is on a playlist at most once.',
                $this->nested($relationship, 'post')['description'] ?? null,
                $url,
            );
            self::assertSame(
                'Removes the supplied members from the `playlists` relationship of a track. A track is on a playlist at most once.',
                $this->nested($relationship, 'delete')['description'] ?? null,
                $url,
            );
            // `cannotReplace()` leaves no PATCH to describe.
            self::assertArrayNotHasKey('patch', $relationship, $url);

            self::assertSame(
                'A track is on a playlist at most once.',
                $this->nested($document, 'components', 'schemas', 'TracksCreateRequest', 'properties', 'data', 'properties', 'relationships', 'properties', 'playlists')['description'] ?? null,
                $url,
            );
            $description = $this->nested($document, 'components', 'schemas', 'TracksPlaylistsRelationship')['description'] ?? null;
            self::assertIsString($description, $url);
            self::assertStringStartsWith('The playlists this track is on. ', $description, $url);
        }
    }

    #[Test]
    public function aTypeThatRendersNoSelfLinkIsDescribedWithoutOne(): void
    {
        $document = $this->decode($this->handle('/docs.json'));
        $mediaType = 'application/vnd.api+json';

        // `devices` opts out of its resource `self` link, so it can't share `ResourceLinks`.
        $links = $this->nested($document, 'components', 'schemas', 'DevicesResourceLinks');
        self::assertArrayNotHasKey('allOf', $links);
        self::assertArrayNotHasKey('properties', $links);
        self::assertSame(
            ['$ref' => '#/components/schemas/DevicesResourceLinks'],
            $this->nested($document, 'components', 'schemas', 'DevicesResource', 'properties', 'links'),
        );
        self::assertArrayNotHasKey(
            'links',
            $this->nested($document, 'paths', '/devices/{id}', 'get', 'responses', '200', 'content', $mediaType, 'example', 'data'),
        );
        self::assertArrayNotHasKey(
            'links',
            $this->nested($document, 'paths', '/devices', 'post', 'responses', '201', 'content', $mediaType, 'example', 'data'),
        );

        // A type that renders it keeps the shared component.
        self::assertSame(
            ['$ref' => '#/components/schemas/ResourceLinks'],
            $this->nested($document, 'components', 'schemas', 'GenresResource', 'properties', 'links'),
        );

        // A served device matches the schema that describes it.
        $created = $this->handle('/devices', 'POST', ['data' => ['type' => 'devices', 'attributes' => ['label' => 'Patio speaker']]]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        self::assertArrayNotHasKey('links', $this->nested($this->decode($created), 'data'));
        $this->assertResponseMatchesGeneratedSchema($created, 'devices', SchemaDocumentKind::Single);
    }

    #[Test]
    public function everyFieldTheDocumentsNeedDeclaresAnExample(): void
    {
        $factory = static::getContainer()->get(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);

        self::assertSame([], $factory->projectionForServer('default')->missingExamples);
        self::assertSame([], $factory->projectionForServer('admin')->missingExamples);
    }

    #[Test]
    public function neitherServersDocumentCarriesASchemaNothingReaches(): void
    {
        $factory = static::getContainer()->get(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);
        $metadata = static::getContainer()->get(MetadataSource::class);
        self::assertInstanceOf(MetadataSource::class, $metadata);

        foreach (['default', 'admin'] as $server) {
            self::assertSame([], SchemaReachability::unreached($factory->forServer($server)->toArray(), $metadata->forServer($server)), $server);
        }
        // `reissues` is only the reissue action's document input, so nothing renders it.
        self::assertArrayNotHasKey('ReissuesResource', $factory->forServer('default')->components->schemas);
    }

    #[Test]
    public function validatingAgainstASchemaTheDocumentDroppedSaysSo(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('The generated document has no "ReissuesDocument" schema, because no operation answers with it.');

        $this->assertBodyMatchesGeneratedComponent('{"data":null}', 'ReissuesDocument');
    }

    /**
     * Finds the OpenAPI parameter object with the given `name` in a parameter list.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @return array<array-key, mixed>
     */
    private function parameterNamed(array $parameters, string $name): array
    {
        foreach ($parameters as $parameter) {
            if (\is_array($parameter) && ($parameter['name'] ?? null) === $name) {
                return $parameter;
            }
        }

        self::fail(\sprintf('No parameter named "%s" in the operation.', $name));
    }

    /**
     * Narrows a nested array path, asserting each level is an array so the deeper offset
     * access PHPStan sees stays typed rather than `mixed`.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private function nested(array $data, string ...$keys): array
    {
        $current = $data;
        foreach ($keys as $key) {
            self::assertIsArray($current);
            self::assertArrayHasKey($key, $current);
            $current = $current[$key];
        }

        self::assertIsArray($current);

        return $current;
    }
}
