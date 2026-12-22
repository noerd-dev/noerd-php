<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use Noerd\Helpers\ListState;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\UsesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesScreenItems::class);

function zzChangeList(string $url): TestResponse
{
    return test()->get($url, [ListState::CHANGED_HEADER => '1'])->assertOk();
}

/**
 * The address a freshly opened list leads to, null while it stays.
 *
 * @param  array<string, string>  $headers
 */
function zzOpenList(string $url = '/zz-items', array $headers = []): ?string
{
    $response = test()->flushHeaders()->get($url, $headers);

    if ($response->isRedirect()) {
        return rawurldecode((string) preg_replace('#^https?://[^/]+#', '', (string) $response->headers->get('Location')));
    }

    $response->assertOk();

    return null;
}

beforeEach(function (): void {
    $this->user = actingAsNoerdUserForApp('ZZSCREEN');
    $this->writeItemScreens([
        'scopes' => [['field' => 'zz_parent_id', 'optional' => true]],
        'filters' => [['field' => 'status', 'label' => 'Status', 'default' => 'open', 'options' => [['value' => 'open', 'label' => 'Open'], ['value' => 'done', 'label' => 'Done']]]],
        'columns' => [['field' => 'title', 'label' => 'Title'], ['field' => 'status', 'label' => 'Status']],
    ]);
    Route::middleware('noerd')->get('zz-written', function (): RedirectResponse {
        Inertia::flash('message', 'Written');

        return redirect('/zz-items');
    });
    $this->routeItems();

    ZzScreenItem::create(['title' => 'Pen', 'status' => 'open']);
    ZzScreenItem::create(['title' => 'Cup', 'status' => 'done']);
});

it('opens with the sorting, filters and rows per page the person chose, without the search and the page', function (): void {
    expect(zzOpenList())->toBeNull();

    zzChangeList('/zz-items?sort=title&direction=desc&filter[status]=done&cf[title]=C&per_page=25&search=Cu&page=1&zz_unknown=');

    $address = zzOpenList();
    parse_str((string) parse_url((string) $address, PHP_URL_QUERY), $query);

    expect($query)->toEqual(['sort' => 'title', 'direction' => 'desc', 'filter' => ['status' => 'done'], 'cf' => ['title' => 'C'], 'per_page' => '25']);
    $this->get($address)->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->has('list.rows', 1)->where('list.sortField', 'title')->where('list.search', ''));
});

it('keeps a filter with a default empty once the person emptied it', function (): void {
    zzChangeList('/zz-items?filter[status]=');

    expect(zzOpenList())->toBe('/zz-items?filter[status]=');
    $this->get('/zz-items?filter[status]=')->assertInertia(fn(AssertableInertia $page) => $page->has('list.rows', 2));
});

it('opens as its YAML says after the person took their choices back', function (): void {
    zzChangeList('/zz-items?sort=title');
    zzChangeList('/zz-items');

    expect(zzOpenList())->toBeNull();
});

it('shows an address with a state of its own and does not keep it', function (): void {
    zzChangeList('/zz-items?sort=title');

    expect(zzOpenList('/zz-items?filter[status]=done'))->toBeNull()
        ->and(zzOpenList('/zz-items?search=Pen'))->toBeNull()
        ->and(zzOpenList())->toBe('/zz-items?sort=title');
});

it('leaves a picker, a frame, the list of one record and a reload as they are', function (): void {
    zzChangeList('/zz-items?sort=title');

    expect(zzOpenList('/zz-items?select=1'))->toBeNull()
        ->and(zzOpenList('/zz-items?zz_parent_id=7'))->toBeNull()
        ->and(zzOpenList('/zz-items', ['X-Noerd-Frame' => 'modal']))->toBeNull()
        ->and(zzOpenList('/zz-items', ['X-Inertia-Partial-Component' => 'zz/ZzScreenItemsList', 'X-Inertia-Partial-Data' => 'list']))->toBeNull();
});

it('keeps the lists of another parameter apart', function (): void {
    zzChangeList('/zz-items?role=customer&sort=title');

    expect(zzOpenList())->toBeNull()
        ->and(zzOpenList('/zz-items?role=supplier'))->toBeNull()
        ->and(zzOpenList('/zz-items?role=customer'))->toBe('/zz-items?role=customer&sort=title');
});

it('keeps the message of a write on the way to the state', function (): void {
    zzChangeList('/zz-items?sort=title');

    $this->get('/zz-written')->assertRedirect('/zz-items');
    expect(zzOpenList())->toBe('/zz-items?sort=title');
    $this->get('/zz-items?sort=title')->assertInertia(fn(AssertableInertia $page) => $page->where('list.sortField', 'title')->hasFlash('message', 'Written'));
});

it('belongs to the person in their tenant', function (): void {
    zzChangeList('/zz-items?sort=title');
    $tenantId = TenantHelper::getSelectedTenantId();

    $other = NoerdTenant::factory()->create();
    $other->addMember($this->user, 'USER');
    TenantHelper::setSelectedTenantId($other->id);
    expect(zzOpenList('/zz-items'))->toBeNull();

    $person = NoerdUser::factory()->create();
    $person->tenants()->attach($tenantId, ['profile_key' => 'USER']);
    $this->actingAs($person);
    expect(zzOpenList())->toBeNull();
});

it('is gone after the sign-out, the one of the application and any other of the guard', function (): void {
    zzChangeList('/zz-items?sort=title');
    expect(session()->has(ListState::SESSION_KEY))->toBeTrue();
    $this->flushHeaders()->post(route('noerd.logout'))->assertRedirect();
    expect(session()->has(ListState::SESSION_KEY))->toBeFalse();

    session([ListState::SESSION_KEY => ['zz' => true]]);
    $this->actingAs($this->user);
    NoerdAuth::guard()->logout();
    expect(session()->has(ListState::SESSION_KEY))->toBeFalse();
});
