<?php

use App\Models\Admin;
use App\Models\Announcement;

/*
 * Announcements are written in Markdown and turned into HTML when they are
 * shown (#565). The stored text stays as typed; the conversion escapes every
 * tag typed into it and drops unsafe links, so staff text read by customers
 * can be laid out but cannot carry script.
 */

function amAnnouncement(string $body): Announcement
{
    return Announcement::create(['title' => 'Maintenance window', 'announcement' => $body, 'published' => true]);
}

it('shows headings, lists, emphasis and links', function () {
    $a = amAnnouncement("## Window\n\n**Sunday** 02:00 to *04:00*\n\n- web\n- mail\n\n[Status page](https://status.example.com)");

    $this->get(route('client.announcements.show', $a))
        ->assertOk()
        ->assertSee('<h2>Window</h2>', false)
        ->assertSee('<strong>Sunday</strong>', false)
        ->assertSee('<em>04:00</em>', false)
        ->assertSee('<li>web</li>', false)
        ->assertSee('href="https://status.example.com"', false);
});

it('shows an image with a safe address', function () {
    $html = amAnnouncement('![Map](https://example.com/map.png)')->bodyHtml();

    expect($html)->toContain('<img src="https://example.com/map.png" alt="Map"');
});

it('escapes HTML typed into an announcement', function () {
    $a = amAnnouncement("<script>alert(1)</script>\n\n<img src=x onerror=alert(2)>");

    $response = $this->get(route('client.announcements.show', $a))->assertOk();

    $response->assertDontSee('<script>alert(1)</script>', false)
        ->assertDontSee('<img src=x onerror', false)
        ->assertSee('&lt;script&gt;', false);
});

it('drops javascript and data links', function (string $href) {
    $html = amAnnouncement("[click]({$href})")->bodyHtml();

    expect($html)->not->toContain($href)
        ->and($html)->toContain('click');
})->with([
    'javascript' => 'javascript:alert(1)',
    'data' => 'data:text/html;base64,PHNjcmlwdD4=',
    'vbscript' => 'vbscript:msgbox(1)',
]);

it('keeps the line breaks of an announcement written as plain text', function () {
    $html = amAnnouncement("Line one\nLine two\n\nNew paragraph")->bodyHtml();

    expect($html)->toContain("Line one<br>\nLine two")
        ->and($html)->toContain('<p>New paragraph</p>');
});

it('lists and feeds the text without Markdown markers', function () {
    amAnnouncement("## Window\n\n**Sunday** & [status](https://status.example.com)");

    $this->get(route('client.announcements.index'))
        ->assertOk()
        ->assertSee('Window Sunday &amp; status', false)
        ->assertDontSee('**Sunday**');

    $this->get(route('client.announcements.rss'))
        ->assertOk()
        ->assertSee('Window Sunday &amp; status', false);
});

it('uses the translated text in the reader\'s language', function () {
    $a = amAnnouncement('**English**');
    $a->translations()->create(['language' => 'de', 'title' => 'Wartung', 'announcement' => '**Deutsch**']);

    expect($a->inLocale('de')->bodyHtml())->toContain('<strong>Deutsch</strong>');
});

it('offers the Markdown toolbar on the admin form', function () {
    amAnnouncement('Existing');

    $this->actingAs(Admin::factory()->create(), 'admin')
        ->get(route('admin.config.announcements'))
        ->assertOk()
        ->assertSee('data-md-wrap', false)
        ->assertSee('id="md-ann-new"', false)
        ->assertSee('id="md-ann-0"', false);
});
