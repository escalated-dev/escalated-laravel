<?php

use Escalated\Laravel\EscalatedServiceProvider;
use Escalated\Laravel\Http\Middleware\WidgetCsrf;
use Escalated\Laravel\Models\Contact;
use Escalated\Laravel\Models\Newsletter\Newsletter;
use Escalated\Laravel\Models\Newsletter\NewsletterDelivery;
use Escalated\Laravel\Models\Newsletter\NewsletterList;
use Escalated\Laravel\Models\Newsletter\NewsletterTemplate;
use Escalated\Laravel\Services\Newsletter\NewsletterPlannerService;
use Escalated\Laravel\Services\Newsletter\NewsletterRendererService;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    config(['escalated.enable_newsletters' => true, 'escalated.newsletters.tracking_enabled' => true]);
    (fn () => $this->registerNewsletterRoutes())->call(app()->getProvider(EscalatedServiceProvider::class));
    Route::getRoutes()->refreshNameLookups();

    $list = NewsletterList::create(['name' => 'L', 'kind' => 'static']);
    $contact = Contact::create(['email' => 'maria@example.com', 'name' => 'Maria']);
    $newsletter = Newsletter::create([
        'subject' => 'X', 'from_email' => 'f@example.com', 'target_list_id' => $list->id, 'status' => 'sent', 'theme' => 'default',
        'body_markdown' => '[Offer](https://landing.example/page?a=1&b=2)',
    ]);
    $this->delivery = NewsletterDelivery::create([
        'newsletter_id' => $newsletter->id, 'contact_id' => $contact->id, 'email_at_send' => $contact->email,
        'status' => 'sent', 'tracking_token' => 'tokABC123',
    ]);
    $this->unsigned = fn (string $url, string $token = 'tokABC123') => "/escalated/n/c/{$token}?u=".rtrim(strtr(base64_encode($url), '+/', '-_'), '=');
});

it('redirects the links it put in the mail', function () {
    preg_match_all('#href="(http://localhost/escalated/n/c/[^"]+)"#', app(NewsletterRendererService::class)->render($this->delivery), $matches);
    $links = array_map('html_entity_decode', $matches[1]);

    $this->get($links[0])->assertRedirect('https://landing.example/page?a=1&b=2');
    expect($this->delivery->fresh()->clicks_count)->toBe(1);

    // Still works once the newsletter and its deliveries are gone.
    $this->delivery->newsletter->delete();
    $this->get($links[0])->assertRedirect('https://landing.example/page?a=1&b=2');
});

it('does not redirect to an address that is not in the newsletter', function () {
    $this->get(($this->unsigned)('https://other.example/'))->assertStatus(400);
    $this->get(($this->unsigned)('https://landing.example/page?a=1&b=2', 'unknown'))->assertStatus(400);
    $this->get(($this->unsigned)('https://other.example/').'&s='.str_repeat('0', 32))->assertStatus(400);
    $this->get('/escalated/n/c/tokABC123?u[]=x')->assertStatus(400);

    expect($this->delivery->fresh()->clicks_count)->toBe(0);
});

it('does not accept the signature of one link for another', function () {
    preg_match('#href="[^"]+s=([a-f0-9]+)"#', app(NewsletterRendererService::class)->render($this->delivery), $matches);

    $this->get(($this->unsigned)('https://other.example/').'&s='.$matches[1])->assertStatus(400);
});

it('still redirects unsigned links from mail sent earlier', function (string $url) {
    $this->get(($this->unsigned)($url))->assertRedirect($url);
})->with(['https://landing.example/page?a=1&b=2']);

it('takes a one-click unsubscribe without a CSRF token', function () {
    $route = Route::getRoutes()->getByName('escalated.newsletters.public.unsubscribe.store');

    expect($route->excludedMiddleware())->toContain(...WidgetCsrf::CSRF_MIDDLEWARE);

    $this->post('/escalated/n/u/tokABC123', ['List-Unsubscribe' => 'One-Click'])->assertOk();
    expect($this->delivery->contact->fresh()->marketing_opt_out_at)->not->toBeNull();
});

it('accepts unsigned links only for mail sent before links were signed', function () {
    $this->delivery->newsletter->targetList->members()->create(['contact_id' => $this->delivery->contact_id]);
    app(NewsletterPlannerService::class)->plan($this->delivery->newsletter);
    NewsletterDelivery::where('newsletter_id', $this->delivery->newsletter_id)->where('tracking_token', '!=', 'tokABC123')->update(['status' => 'sent']);
    $planned = NewsletterDelivery::where('tracking_token', '!=', 'tokABC123')->sole();

    $this->get(($this->unsigned)('https://landing.example/page?a=1&b=2', $planned->tracking_token))->assertStatus(400);

    preg_match('#href="(http://localhost/escalated/n/c/[^"]+)"#', app(NewsletterRendererService::class)->render($planned), $matches);
    $this->get(html_entity_decode($matches[1]))->assertRedirect('https://landing.example/page?a=1&b=2');
});

it('does not take unsigned links from a template changed after the mail was sent', function () {
    $template = NewsletterTemplate::create(['name' => 'T', 'theme' => 'default', 'body_markdown' => '[Offer](https://landing.example/)']);
    $this->delivery->newsletter->update(['body_markdown' => null, 'template_id' => $template->id]);
    $this->delivery->update(['sent_at' => now()]);
    $this->get(($this->unsigned)('https://landing.example/'))->assertRedirect('https://landing.example/');

    $this->travel(1)->minutes();
    $template->update(['body_markdown' => '[Offer](https://other.example/)']);

    $this->get(($this->unsigned)('https://other.example/'))->assertStatus(400);
});

it('shows a newsletter in the browser with direct links', function () {
    $html = $this->get('/escalated/n/v/tokABC123')->assertOk()->getContent();

    expect($html)->toContain('href="https://landing.example/page?a=1&amp;b=2"')
        ->not->toContain('/escalated/n/c/')
        ->toContain('/escalated/n/o/tokABC123.gif');
});

it('accepts links signed with a previous application key', function () {
    preg_match('#href="(http://localhost/escalated/n/c/[^"]+)"#', app(NewsletterRendererService::class)->render($this->delivery), $matches);
    $link = html_entity_decode($matches[1]);
    $this->delivery->newsletter->delete();
    $old = config('app.key');
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

    $this->get($link)->assertStatus(400);

    config(['app.previous_keys' => [$old]]);
    $this->get($link)->assertRedirect('https://landing.example/page?a=1&b=2');
});
