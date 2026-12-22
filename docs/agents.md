# AI Agents

An agent is a class of the [Laravel AI SDK](https://laravel.com/docs/ai-sdk): instructions for a model and the tools it may
use. With `noerd/agents-php` such an agent works with your records. It searches, reads and writes the
[resources](resources.md) of your application through the same rules as a form, every run is logged with its cost, and
where you want it, a person approves what the agent proposes.

Agents work in the background: a job, a schedule or a button starts them. A person who wants to talk to the application
uses their own assistant, such as Claude, over [MCP](mcp.md).

## Installation

```bash
composer require noerd/agents-php
php artisan noerd:install-agents
npm run build
```

Accept the migration when the command asks. The setup now has three more pages, **AI Usage**, **AI Budget** and **AI Agents**.

The package brings the Laravel AI SDK and `noerd/mcp-php` along, because an agent uses the same tools as an assistant over
[MCP](mcp.md). Set that package up with `php artisan noerd:install-mcp`, or switch its endpoint off with `NOERD_MCP_ENABLED=false`: the
agents keep their tools.

After an update of the package run `php artisan noerd:update-agents`, or `noerd:update-all` for every package.

Then set the key of a provider in your `.env`:

```env
ANTHROPIC_API_KEY=sk-ant-…
```

The AI SDK supports many providers, see [its configuration](https://laravel.com/docs/ai-sdk#configuration).

## Your First Agent

The agent of this page tidies up the customers of a sales app. It gets there in four steps: write the class, open the
records, register the agent and choose the account it works as.

### Writing the Agent

Create the class with the command of the AI SDK:

```bash
php artisan make:agent CustomerCleanupAgent
```

Add the trait `UsesResourceTools`. It gives the agent the tools for your records, so you do not write a `tools()` method:

```php
namespace App\Ai\Agents;

use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;
use Noerd\Agents\Agents\Concerns\UsesResourceTools;

#[Provider(Lab::Anthropic)]
#[MaxSteps(30)]
class CustomerCleanupAgent implements Agent, HasTools
{
    use Promptable;
    use UsesResourceTools;

    public function __construct(private readonly int $tenantId) {}

    public function instructions(): string
    {
        return 'Correct the spelling of city names and write phone numbers in international notation. '
            .'Change nothing else, and leave a value alone when you are not sure.';
    }

    protected function agentTenantId(): int
    {
        return $this->tenantId;
    }
}
```

`agentTenantId()` says in which [tenant](tenants.md) the agent works.

### Opening the Records

An agent reaches a list or a form only if its YAML names the channel `agent`. The generators write the line commented out:

```yaml
# app-configs/sales/lists/customers-list.yml
channels:
  - screen
  - mcp
  - agent
```

The list gives the agent `list_customers`. Open `details/customer-detail.yml` as well, and it gets `get_customer`,
`create_customer`, `update_customer` and `delete_customer`. The tools are the same as [over MCP](mcp.md#the-tools), with
the fields the YAML shows. `mcp` does not open `agent`: you decide it file by file.

### Registering the Agent

Name the agent and the tools it needs in a service provider:

```php
use App\Ai\Agents\CustomerCleanupAgent;
use Noerd\Agents\Services\AgentRegistryService;

public function boot(): void
{
    app(AgentRegistryService::class)->register(
        CustomerCleanupAgent::class,
        'Customer cleanup',
        resources: ['customer' => ['list_customers', 'update_customer']],
    );
}
```

`resources` takes the key of a resource and the tools of it. `resources: ['customer']` gives every tool the YAML opens.
Name only what the job needs: this agent can neither create nor delete a customer, whatever the model decides to do.
With `settings: ['sales']` it also gets the tools for [settings](settings-page.md) whose YAML names `agent`.

### Choosing the Agent User

An agent acts as an account of its own, never as "the system". Its permissions decide what it may do, and the history
of a record names it.

1. Create the account under **Setup → Users** and tick **AI agent**. It can never sign in.
2. Choose it for the agent under **Setup → AI Agents**.

![An agent with its user and its tools](https://noerd.dev/assets/ai-agent.png)

The form lists the tools the agent really gets in this tenant, and says why one is missing. Without an agent user
the agent has no tools.

So three things decide together, and each one can only take something away:

| What | Where |
|---|---|
| The channel `agent` | `channels:` of the list, form, dialog or settings YAML |
| The registration | `AgentRegistryService::register()` |
| The permissions of the agent user | its profile, and the grants of a permissions module |

> **Note:** Without a permissions module an account with the profile `USER` may do everything the other two leave open. See
> [Permissions](permissions.md).

## Running an Agent

Wrap the call in `AiRunLoggerService::track()`. It logs the run, counts its tokens and stops an agent whose budget is used
up. An agent needs seconds or minutes, so run it in a job:

```php
namespace App\Jobs;

use App\Ai\Agents\CustomerCleanupAgent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Noerd\Helpers\TenantHelper;
use Noerd\Agents\Services\AiRunLoggerService;

class CleanUpCustomers implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public function handle(): void
    {
        $tenantId = TenantHelper::requireTenantId();
        $prompt = 'Check the customers that were created since yesterday.';

        AiRunLoggerService::track(
            agentClass: CustomerCleanupAgent::class,
            callback: fn () => (new CustomerCleanupAgent($tenantId))->prompt($prompt),
        );
    }
}
```

A job works in the tenant it was dispatched in. A button that starts it is an [action](actions.md) whose `handle()` calls
`CleanUpCustomers::dispatch()`. A schedule names the tenant:

```php
use App\Jobs\CleanUpCustomers;
use Illuminate\Support\Facades\Schedule;
use Noerd\Models\NoerdTenant;
use Noerd\Services\TenantContextService;

Schedule::call(function (): void {
    foreach (NoerdTenant::query()->pluck('id') as $tenantId) {
        TenantContextService::run($tenantId, function (): void {
            CleanUpCustomers::dispatch();
        });
    }
})->name('clean-up-customers')->dailyAt('02:00');
```

> **Note:** Write the inner function with a body, as above. A short `fn () => CleanUpCustomers::dispatch()` hands the job on, and
> it is dispatched only after the tenant is gone. See [Tenants](tenants.md).

`track()` returns the answer of the agent and throws again what the agent throws. Use it for every agent, also for one
without tools that only writes a text or extracts data, and for embeddings. A stream stays `running` in the log until it was read.

| Argument | What it is |
|---|---|
| `agentClass` | The class of the agent; its short name appears in the log |
| `callback` | Calls the agent |
| `tenantId`, `userId` | Who the run belongs to; the current tenant and person without them |
| `provider`, `model` | Only for an agent that chooses them while it runs instead of with `#[Provider]` and `#[Model]` |

## What an Agent Can Use

An agent gets the tools for records and the [actions, dialogs and lookups](actions.md) the open screens name. Two things
differ from a person at the screen:

- **It asks nobody.** An action that asks "Are you sure?" on the screen runs at once. Open a step that sends, books or
  deletes only on purpose, and give the agent a [proposal](#letting-a-person-decide) instead where a person should decide.
- **It cannot do what only a screen can**, such as uploading a file from a disk.

To close one button of an open screen for agents, name the channels of the button, see
[Access & Channels](access.md#one-step-on-fewer-channels).

You can combine the record tools with the tools of the AI SDK, for example a web search:

```php
use Laravel\Ai\Providers\Tools\WebSearch;

use UsesResourceTools {
    tools as resourceTools;
}

public function tools(): iterable
{
    return [...$this->resourceTools(), new WebSearch(maxSearches: 5)];
}
```

> **Warning:** A web page, a mail or an uploaded document may contain text that tries to steer the agent. Give an agent
> that reads such content only the tools its job needs, and none that lists or changes other records.

## Logs, Costs and Budget

Administrators find every run under **Setup → AI Usage**, with the agent, the model, the account, the status, the tokens and
the cost. A run opens with its tool calls, each with its arguments and, when it was refused, the reason. Passwords, tokens and
write-only fields are stored as `[redacted]`. The arguments are business data, so delete old ones on a schedule:

```php
Schedule::command('noerd-agents:prune-tool-calls')->daily();
```

It keeps 90 days (`tool_calls.retention_days`).

![The runs of the agents with their tokens and costs](https://noerd.dev/assets/ai-usage.png)

Limit what a tenant may spend per calendar month, in US dollars:

```env
NOERD_AI_MONTHLY_LIMIT_USD=50
```

Give one tenant a budget of its own, no limit, or the default again:

```bash
php artisan noerd-agents:set-limit 3 120
php artisan noerd-agents:set-limit 3 --unlimited
php artisan noerd-agents:set-limit 3 --default
```

Administrators see under **Setup → AI Budget** how much of it is used, which day of the month it is, and whether the
spending is ahead of that day.

Once the budget is used up, `track()` throws an `AiBudgetExceededException`, and a running agent stops before its next
step. Ask first when a person waits for the result:

```php
use Noerd\Agents\Services\AiBudgetService;

if (! AiBudgetService::hasRemaining($tenantId)) {
    return __('The AI budget of this month is used up.');
}
```

The package ships the prices of the common models of Anthropic, OpenAI and Voyage AI. To add a model or correct a price, publish
`config/noerd-agents.php` with `php artisan vendor:publish --tag=noerd-agents-config` and name only that model in `pricing.models`; the
others keep the shipped price. A model without a price is charged the fallback price. `php artisan noerd-agents:recalculate-ai-costs` fills in the cost of runs stored without one.

| Key | Default | What it decides |
|---|---|---|
| `limits.monthly_usd` | `NOERD_AI_MONTHLY_LIMIT_USD`, no limit | The budget of every tenant per month |
| `pricing.models` | empty | Your own prices over the shipped ones, in US dollars per million tokens, by provider and model |
| `pricing.tools` | empty | The same for tools the provider runs, in US dollars per call. The web search of Anthropic is shipped |
| `pricing.fallback` | `10` in, `50` out | The price of a model that is not listed |
| `tool_calls.retention_days` | `90` | How long tool calls stay in the log |
| `anthropic.workspace_id` | `ANTHROPIC_WORKSPACE_ID` | The workspace, needed with an organization-level key |

## Letting a Person Decide

Some changes should not happen without a person: sending a reminder, cancelling an order, changing a price. Then the agent
does not write. It answers with data, your code stores that data as a proposal, and a person approves, corrects or
rejects it.

### Writing a Handler

A handler describes one kind of proposal: how it reads, which form shows it and what happens on approval.

```php
namespace App\Ai\Confirmations;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Noerd\Agents\Confirmations\AiConfirmationHandler;
use Noerd\Agents\Data\ModalTarget;
use Noerd\Agents\Data\ReviewForm;
use Noerd\Agents\Models\AiConfirmation;

class UpdateCustomerHandler implements AiConfirmationHandler
{
    public static function type(): string
    {
        return 'update_customer';
    }

    public static function scope(): string
    {
        return 'sales';
    }

    public static function shownModels(): array
    {
        return [Customer::class];
    }

    public function label(): string
    {
        return __('Change customer');
    }

    public function summarize(array $payload, ?Model $subject): string
    {
        return $subject?->name.': '.implode(', ', array_keys($payload));
    }

    public function describe(AiConfirmation $confirmation): array
    {
        return array_map(strval(...), $confirmation->payload);
    }

    public function reviewForm(AiConfirmation $confirmation): ?ReviewForm
    {
        return new ReviewForm(
            yaml: 'sales::customer-detail',
            modelClass: Customer::class,
            values: $confirmation->payload,
            modelId: $confirmation->subject_id,
        );
    }

    public function reviewedValues(array $formValues): array
    {
        return Arr::only($formValues, ['city', 'phone']);
    }

    public function apply(AiConfirmation $confirmation): ?Model
    {
        $customer = Customer::query()->findOrFail($confirmation->subject_id);
        $customer->update($confirmation->payload);

        return $customer;
    }

    public function subjectLabel(?Model $subject): ?string
    {
        return $subject?->name;
    }

    public function subjectTarget(AiConfirmation $confirmation): ?ModalTarget
    {
        return new ModalTarget('sales.customers.edit', ['modelId' => $confirmation->subject_id], __('Open customer'));
    }

    public function resultTarget(AiConfirmation $confirmation): ?ModalTarget
    {
        return $this->subjectTarget($confirmation);
    }

    public function prerequisite(AiConfirmation $confirmation): ?AiConfirmation
    {
        return null;
    }
}
```

| Method | What it answers |
|---|---|
| `type()`, `scope()` | The key of this kind of proposal, and the app it belongs to |
| `shownModels()` | The models a proposal shows records of; who may read all of them sees it |
| `label()`, `summarize()` | What the list of proposals shows |
| `describe()` | The proposal as label and value, for a proposal without a form |
| `reviewForm()` | The form YAML that shows the proposal, filled with its values; the changed fields are marked. `null` shows `describe()` and an Approve button |
| `reviewedValues()` | Picks from the whole form what belongs into the proposal, for example what the person corrected |
| `apply()` | Carries the proposal out, inside a transaction, and returns the record |
| `subjectLabel()`, `subjectTarget()` | The record the proposal is about, and the link to it |
| `resultTarget()` | The link to the result of an approved proposal |
| `prerequisite()` | Another open proposal that should be decided first; it is suggested, not enforced |

Register it in a service provider:

```php
use App\Ai\Confirmations\UpdateCustomerHandler;
use Noerd\Agents\Confirmations\AiConfirmationRegistryService;

app(AiConfirmationRegistryService::class)->register(UpdateCustomerHandler::class);
```

### Making a Proposal

```php
use App\Ai\Confirmations\UpdateCustomerHandler;
use Noerd\Agents\Confirmations\AiConfirmationService;

app(AiConfirmationService::class)->proposeOrApply(
    $customer->tenant_id,
    UpdateCustomerHandler::type(),
    $customer,
    ['city' => 'Munich', 'phone' => '+49 89 123456'],
);
```

The proposal waits in the list **AI Confirmations**. Link the list in the [navigation](navigation.md) of your app, with the
scope of your handler:

```yaml
- title: AI Confirmations
  route: noerd-agents.ai-confirmations.index
  arguments:
    scope: sales
```

A click opens the form with the proposed values. The person corrects them if needed and approves. If `apply()` fails, the
proposal stays open and shows the message of the exception, so write one a person understands. The text of a database error stays
in the log. Over MCP `get_ai_confirmation` shows the proposed values, and the same decision is
`approve_ai_confirmation` and `reject_ai_confirmation`.

Deciding needs the permission the change itself needs: here, to write customers. A handler with a rule of its own
implements `Noerd\Agents\Confirmations\AuthorizesDecision`. A person who may neither decide a proposal nor read its
`shownModels()` does not see it, in the list as over MCP.

### Applying Without a Review

A tenant that trusts an agent can switch the review off, per kind of proposal. `proposeOrApply()` then applies the change
at once and keeps the proposal as a record of it:

```php
use Noerd\Agents\Models\AiConfirmationSetting;

AiConfirmationSetting::set($tenantId, UpdateCustomerHandler::type(), requiresConfirmation: false);
```

Offer the switch on a [settings page](settings-page.md) of your app.

### Further Methods

| Method of `AiConfirmationService` | What it does |
|---|---|
| `propose()` | Stores a proposal and never applies it |
| `proposeOrApplyForReview()` | Like `proposeOrApply()`, for a proposal a person started from a list: a failure is returned with the open proposal instead of thrown |
| `pendingCount($tenantId, $scope)` | How many proposals wait that the signed-in person sees, for a dashboard card |
| `pendingFor($record, $type)` | The open proposals of one record |
| `pendingBySubject($types, $modelClass, $ids)` | The open proposals of the records of one page, in one query |
| `targetFor($confirmation)` | Where a person goes with the proposal: the review, or the result |

Two interfaces extend a handler. `HasOwnReviewScreen` sends the person to a [custom page](custom-pages.md) of yours instead of
the form. `HasReviewFormActions` adds buttons above the form that fill in values.

## Testing

Never call a real model in a test. The AI SDK fakes an agent, and a faked tool call runs the real tool:

```php
use App\Ai\Agents\CustomerCleanupAgent;
use App\Jobs\CleanUpCustomers;
use App\Models\Customer;
use Laravel\Ai\Responses\Data\ToolCall;
use Noerd\Enums\Profile;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Agents\Models\AgentUser;
use Noerd\Agents\Models\AiAgentSetting;

it('corrects a customer as the agent user', function (): void {
    $tenantId = actingAsNoerdUserForApp('SALES')->selected_tenant_id;
    $agentUser = NoerdUser::factory()->create();
    NoerdTenant::query()->findOrFail($tenantId)->addMember($agentUser, Profile::User->value);
    AgentUser::query()->create(['noerd_user_id' => $agentUser->id]);
    AiAgentSetting::query()->create(['agent' => 'CustomerCleanupAgent', 'noerd_user_id' => $agentUser->id]);
    $customer = Customer::factory()->create(['tenant_id' => $tenantId, 'city' => 'Munchen']);

    CustomerCleanupAgent::fake([
        new ToolCall('call-1', 'update_customer', ['id' => $customer->id, 'city' => 'Munich']),
        'One customer corrected.',
    ]);

    CleanUpCustomers::dispatchSync();

    expect($customer->refresh()->city)->toBe('Munich');
});
```

See [Testing](testing.md) for `actingAsNoerdUserForApp()`.

## Checking What Agents Reach

```bash
php artisan noerd:channels --channel=agent -v
```

The command lists every tool the YAML files open for agents. What one agent gets in one tenant stands in its form under
**Setup → AI Agents**.
