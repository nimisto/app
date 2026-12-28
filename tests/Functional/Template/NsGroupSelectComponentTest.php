<?php

declare(strict_types=1);

namespace App\Tests\Functional\Template;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/**
 * The shared NS-group selector's own contract, rendered directly rather than
 * through one of its callers.
 *
 * The empty-list branch is the reason this exists. Every current caller guards
 * the case before rendering – the three creation forms because their controllers
 * redirect with `zone.creation_unavailable`, the change-NS-group modal because it
 * only renders above two options – so no controller test can reach it, and a
 * fifth caller inherits none of those guards. Handed nothing to offer, the
 * combobox would render zero options, show a blank label, and submit `''`, which
 * `resolveNsGroupForUser()` turns into the no-group RuntimeException: a silent
 * dead end. The component refuses to render a control at all instead.
 */
class NsGroupSelectComponentTest extends KernelTestCase
{
    private const TEMPLATE = 'components/ns_group_select.html.twig';

    public function testAnEmptyGroupListRendersNoSubmittableControl(): void
    {
        $html = $this->render(['ns_groups' => [], 'empty_message' => 'No nameserver group is available.']);

        $this->assertStringNotContainsString('name="ns_group_id"', $html);
        $this->assertStringNotContainsString('customSelect', $html);
        $this->assertStringContainsString('No nameserver group is available.', $html);
    }

    public function testAGroupListRendersTheControl(): void
    {
        $html = $this->render(['ns_groups' => [['id' => 7, 'name' => 'RU']]]);

        $this->assertStringContainsString('name="ns_group_id"', $html);
        $this->assertStringContainsString('customSelect', $html);
    }

    /**
     * Every option is a real group. The reverse form used to lead with an
     * empty-valued "Default group" entry standing for "whichever group the
     * server picks"; it now preselects that group by name, and no caller may
     * offer a value the customer cannot see the consequence of.
     */
    public function testEveryOfferedOptionIsARealGroup(): void
    {
        $html = $this->render(['ns_groups' => [['id' => 7, 'name' => 'RU'], ['id' => 9, 'name' => 'EU']]]);

        // The option list is html_attr-escaped inside x-data, so assert on the
        // encoded empty-value option rather than on any label's prose.
        $this->assertStringNotContainsString('&quot;value&quot;&#x3A;&quot;&quot;', $html);
        $this->assertStringContainsString("customSelect({ value: '7'", $html);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(array $context): string
    {
        self::bootKernel();

        /** @var Environment $twig */
        $twig = static::getContainer()->get(Environment::class);

        return $twig->render(self::TEMPLATE, $context);
    }
}
