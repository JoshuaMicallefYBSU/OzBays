<?php

namespace Tests\Feature;

use App\Notifications\SystemNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class NewsNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_article_goes_to_everyone_with_general_announcements_on_but_its_author(): void
    {
        Notification::fake();
        $on = $this->member(2);
        $off = $this->member(3, settings: ['news_general' => 0]);
        $author = $this->member(1, 'Developer');

        $this->actingAs($author)->post(route('dashboard.admin.news.store'), [
            'subject' => 'Hello', 'excerpt' => 'Short', 'body' => 'Long',
        ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard.admin.news.index'));

        Notification::assertSentTo($on, SystemNotification::class);
        Notification::assertNotSentTo([$off, $author], SystemNotification::class);
    }
}
