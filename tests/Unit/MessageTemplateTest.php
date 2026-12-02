<?php

namespace Tests\Unit;

use App\Generation\MessageTemplate;
use PHPUnit\Framework\TestCase;

class MessageTemplateTest extends TestCase
{
    public function test_the_three_supported_variables_are_accepted_with_or_without_inner_spaces(): void
    {
        $text = 'Merhaba {{first_name}} {{ last_name }}, {{city}} için!';

        $this->assertSame([], MessageTemplate::problems($text));
        $this->assertSame(['first_name', 'last_name', 'city'], MessageTemplate::variables($text));
    }

    public function test_an_unknown_variable_is_rejected_by_name(): void
    {
        $problems = MessageTemplate::problems('Merhaba {{first_name}}, kodun {{discount_code}}');

        $this->assertCount(1, $problems);
        $this->assertStringContainsString('{{discount_code}}', $problems[0]);
    }

    public function test_an_unclosed_or_stray_brace_pair_is_rejected(): void
    {
        $this->assertNotSame([], MessageTemplate::problems('Merhaba {{first_name, nasılsın?'));
        $this->assertNotSame([], MessageTemplate::problems('Merhaba first_name}}'));
    }

    public function test_rendering_fills_values_and_leaves_a_missing_one_empty_without_a_fallback(): void
    {
        $text = 'Merhaba {{first_name}} {{ last_name }}!';

        $this->assertSame('Merhaba Ayşe Yılmaz!', MessageTemplate::render($text, ['first_name' => 'Ayşe', 'last_name' => 'Yılmaz']));
        $this->assertSame('Merhaba  Yılmaz!', MessageTemplate::render($text, ['first_name' => null, 'last_name' => 'Yılmaz']));
    }
}
