<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Noerd\Models\NoerdUser;
use Noerd\Resources\Definition\DialogFields;

/**
 * A step on a record beyond create, update and delete, guarded by the permission of `$permission`.
 */
final readonly class ResourceAction
{
    /**
     * @param  list<string>|null  $channels  null: every channel
     * @param  class-string<Step>  $class
     */
    public function __construct(
        public string $name,
        public string $description,
        public Operation $permission,
        public bool $needsRecord,
        public string $class,
        public bool $destructive = false,
        public bool $bulk = false,
        public ?string $confirm = null,
        public ?string $requires = null,
        public ?string $dialog = null,
        public ?array $channels = null,
    ) {}

    /** Whether it runs on the channel; never on the REST API, which serves records only. */
    public function runsOn(string $channel): bool
    {
        return ResourceContext::runsSteps($channel) && ($this->channels === null || in_array($channel, $this->channels, true));
    }

    public function opensDialog(): bool
    {
        return $this->dialog !== null;
    }

    /**
     * The fields of its dialog YAML on the channel; none without a dialog.
     *
     * @return list<Field>
     */
    public function fields(string $channel = ResourceContext::SCREEN): array
    {
        return $this->dialog === null ? [] : DialogFields::forDialog($this->dialog, $channel);
    }

    public function step(?NoerdUser $user): Step
    {
        return app($this->class)->actingAs($user);
    }
}
