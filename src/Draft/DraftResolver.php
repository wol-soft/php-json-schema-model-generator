<?php

declare(strict_types=1);

namespace PHPModelGenerator\Draft;

use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use WeakMap;

/**
 * Owns the built (immutable) Draft registry cache. Kept separate from GeneratorConfiguration,
 * which is part of the public library interface, so this cache and its resolution logic don't
 * live directly on that public surface - GeneratorConfiguration keeps the configured draft (or
 * draft factory) itself and passes it in on each call, since the resolver has no way to be
 * notified of a later setDraft() call otherwise.
 */
class DraftResolver
{
    /**
     * Built (immutable) Draft registries, keyed by draft instance. Keyed by instance rather than by draft class: two
     * instances of one class may define different drafts (a configurable draft, a wrapper around another draft), and
     * a class key would hand the registry of the first instance to every other one. A WeakMap rather than an
     * spl_object_id() key: an id is reused once its object is gone, which could return the registry of a discarded
     * draft for a new one.
     *
     * @var WeakMap<DraftInterface, Draft>
     */
    private WeakMap $builtDraftCache;

    public function __construct()
    {
        $this->builtDraftCache = new WeakMap();
    }

    /**
     * Resolve the active draft for the given schema (via DraftFactoryInterface::getDraftForSchema
     * when a factory is configured) and build its immutable Draft registry, caching the result per
     * draft instance so repeated calls for the same draft don't rebuild it.
     */
    public function getBuiltDraft(DraftInterface | DraftFactoryInterface $draft, JsonSchema $propertySchema): Draft
    {
        $draftInterface = $draft instanceof DraftFactoryInterface
            ? $draft->getDraftForSchema($propertySchema)
            : $draft;

        return $this->builtDraftCache[$draftInterface] ??= $draftInterface->getDefinition()->build();
    }
}
