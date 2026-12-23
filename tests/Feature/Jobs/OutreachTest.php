<?php

namespace Tests\Feature\Jobs;

use App\Models\InterestRequest;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class OutreachTest extends TestCase
{
    use MakesUsers;

    public function test_a_company_can_only_contact_active_candidates(): void
    {
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        $message = ['message' => 'QA Test message that is long enough.'];

        foreach ([$this->user('company'), $this->user('super_admin'), $this->user('candidate', ['is_active' => false])] as $target) {
            $this->actingAs($company)->post("/interests/send/{$target->id}", $message)
                ->assertSessionHasErrors(['message' => 'You can only contact active candidates.']);
        }
        $this->assertSame(0, InterestRequest::count());

        $this->actingAs($company)->post("/interests/send/{$this->user()->id}", $message)->assertSessionHasNoErrors();
        $this->assertSame(1, InterestRequest::count());
    }
}
