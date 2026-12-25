<?php

declare(strict_types=1);

namespace Inferno\Api;

/** What an API key may do, on top of the permissions of the member it acts as. */
enum ApiScope: string
{
    /** Read forums, threads, posts and member profiles. */
    case Read = 'read';
    /** Start threads, reply, react and change what the member wrote. */
    case Write = 'write';
    /** Do what the member may do as a moderator. */
    case Moderate = 'moderate';
    /** Do what the member may do as an administrator; only full administrators give it. */
    case Admin = 'admin';
}
