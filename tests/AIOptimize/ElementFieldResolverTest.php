<?php

namespace Anytech\SEO\Tests\AIOptimize;

use Anytech\SEO\AIOptimize\Model\AIOptimizeTarget;
use Anytech\SEO\AIOptimize\Service\ElementFieldResolver;
use SilverStripe\Dev\SapphireTest;

class ElementFieldResolverTest extends SapphireTest {
    protected $usesDatabase = false;

    public function testKeyRoundTrip(): void {
        $key = ElementFieldResolver::makeKey(42, 'Content');
        $this->assertSame('el_42_Content', $key);
        $this->assertTrue(ElementFieldResolver::isElementKey($key));
        $this->assertSame([42, 'Content'], ElementFieldResolver::parseKey($key));
    }

    public function testPlainFieldIsNotAnElementKey(): void {
        $this->assertFalse(ElementFieldResolver::isElementKey('MetaDescription'));
        $this->assertNull(ElementFieldResolver::parseKey('MetaDescription'));
    }

    public function testKeyPreservesUnderscoredFieldNames(): void {
        // Only the "el_{id}_" prefix is structural; the field name keeps its own underscores.
        $key = ElementFieldResolver::makeKey(7, 'Some_Field');
        $this->assertSame([7, 'Some_Field'], ElementFieldResolver::parseKey($key));
    }

    public function testElementFieldMapUnpacksSelection(): void {
        $target = AIOptimizeTarget::create();
        $target->ElementFields = json_encode([
            'App\\Blocks\\ContentBlock::Content',
            'App\\Blocks\\HeroBlock::Heading',
            'App\\Blocks\\HeroBlock::Subheading',
        ]);

        $this->assertSame([
            'App\\Blocks\\ContentBlock' => ['Content'],
            'App\\Blocks\\HeroBlock' => ['Heading', 'Subheading'],
        ], $target->getElementFieldMap());
    }

    public function testEmptyElementFieldsYieldEmptyMap(): void {
        $this->assertSame([], AIOptimizeTarget::create()->getElementFieldMap());
    }
}
