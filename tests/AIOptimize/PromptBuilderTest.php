<?php

namespace Anytech\SEO\Tests\AIOptimize;

use Anytech\SEO\AIOptimize\Service\PromptBuilder;
use SilverStripe\Dev\SapphireTest;

class PromptBuilderTest extends SapphireTest {
    protected $usesDatabase = false;

    public function testSchemaHasAPropertyPerField(): void {
        $schema = PromptBuilder::create()->schema(['Content', 'MetaDescription']);

        $this->assertSame('optimized_content', $schema['name']);
        $this->assertArrayHasKey('Content', $schema['parameters']['properties']);
        $this->assertArrayHasKey('MetaDescription', $schema['parameters']['properties']);
        $this->assertSame('string', $schema['parameters']['properties']['Content']['type']);
        $this->assertSame(['Content', 'MetaDescription'], $schema['parameters']['required']);
    }
}
