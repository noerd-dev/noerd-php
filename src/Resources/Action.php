<?php

declare(strict_types=1);

namespace Noerd\Resources;

/**
 * A direct step on a resource beyond create, update and delete: `handle()` takes the record and services, never input.
 */
abstract class Action extends Step {}
