<?php

namespace Tests\Support;

use App\Models\Category;
use App\Models\Reply;
use App\Models\Topic;
use App\Models\User;

/** Questions and answers for forum tests, posted the way a person does it. */
trait MakesForum
{
    protected const ANSWER = '<p>A useful QA Test answer</p>';

    protected function category(array $attrs = []): Category
    {
        return Category::firstOrCreate(['slug' => $attrs['slug'] ?? 'qa-test'], $attrs + ['name' => 'QA Test', 'is_active' => true]);
    }

    protected function topic(User $owner, array $attrs = []): Topic
    {
        return Topic::create($attrs + [
            'user_id' => $owner->id, 'category_id' => $this->category()->id, 'title' => 'QA Test topic',
            'slug' => 'qa-test-'.uniqid(), 'body' => '<p>QA Test body</p>', 'status' => 'open',
        ]);
    }

    protected function reply(User $author, Topic $topic, string $body = self::ANSWER): Reply
    {
        // Two answers with the same words in one minute count as a double click.
        $body = $body === self::ANSWER ? '<p>A useful QA Test answer '.uniqid().'</p>' : $body;
        $this->actingAs($author)->post("/forum/{$topic->id}/reply", ['body' => $body])->assertSessionHasNoErrors();

        return Reply::latest('id')->first();
    }

    /** What the question form sends. */
    protected function question(array $changes = []): array
    {
        return $changes + [
            'title' => 'QA Test question about queues', 'category_id' => $this->category()->id, 'tags' => [],
            'body'  => '<p>A QA Test question with more than thirty characters of text.</p>',
        ];
    }
}
