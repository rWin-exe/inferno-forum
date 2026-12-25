<?php

declare(strict_types=1);

namespace Inferno\Import\Nodebb;

/**
 * NodeBB's data as it keeps it, whichever database holds it: objects
 * ("hashes") of fields, sorted sets, sets and plain values, each under a
 * key such as "user:12" or "tid:5:followers". Values come back as text,
 * as Redis gives them, whatever type MongoDB or PostgreSQL stored.
 */
interface NodebbStore
{
    /**
     * @param list<string> $keys
     * @return array<string, array<string, string>> key => fields, for the keys that exist
     */
    public function hashes(array $keys): array;

    /**
     * @param list<string> $keys
     * @return array<string, list<array{string, float}>> key => [member, score] in the order of the scores,
     *         for the sorted sets that exist
     */
    public function sorted(array $keys): array;

    /**
     * The members of sets, or of sorted sets without their scores (NodeBB kept some lists one way
     * in older versions and the other in newer ones).
     *
     * @param list<string> $keys
     * @return array<string, list<string>> key => members, for the keys that exist
     */
    public function members(array $keys): array;

    /** A plain value ("confirm:byUid:12"), or null when there is none. */
    public function value(string $key): ?string;

    /** Where the data is, for messages. */
    public function describe(): string;
}
