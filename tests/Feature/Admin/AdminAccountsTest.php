<?php

namespace Tests\Feature\Admin;

use Tests\Support\MakesUsers;
use Tests\TestCase;

class AdminAccountsTest extends TestCase
{
    use MakesUsers;

    public function test_the_company_switch_changes_companies_only(): void
    {
        $owner = $this->user('super_admin');
        $company = $this->user('company');
        $others = [$owner, $this->user('sub_admin'), $this->user('candidate')];

        foreach ([$this->user('sub_admin'), $owner] as $admin) {
            foreach ($others as $other) {
                $this->actingAs($admin)->post("/admin/companies/{$other->id}/toggle")->assertNotFound();
                $this->assertTrue((bool) $other->fresh()->is_active);
            }
        }

        $this->actingAs($this->user('sub_admin'))->post("/admin/companies/{$company->id}/toggle")->assertRedirect();
        $this->assertFalse((bool) $company->fresh()->is_active);
    }

    public function test_the_account_tables_send_only_what_they_show(): void
    {
        $this->user('candidate', ['phone' => '99900111222', 'salary_expectation' => 7654321, 'location' => 'Pune']);
        $this->user('company', ['phone' => '99900111333', 'company_name' => 'QA Test Ltd', 'industry' => 'IT']);
        $this->actingAs($this->user('sub_admin'));
        $row = function (string $page, string $prop) {
            $row = $this->get($page)->assertOk()->viewData('page')['props'][$prop]['data'][0];
            ksort($row);

            return array_keys($row);
        };

        $this->assertSame(['created_at', 'email', 'id', 'is_active', 'location', 'name', 'total_rank_score'], $row('/admin/users', 'users'));
        $this->assertSame(['company_name', 'created_at', 'email', 'id', 'industry', 'is_active', 'job_listings_count', 'name', 'sent_interests_count'], $row('/admin/companies', 'companies'));
    }
}
