<?php

declare(strict_types=1);

namespace Tests;

use BladeUI\SelfhstIcons\Enums\Selfhst;
use BladeUI\SelfhstIcons\Enums\SelfhstDark;
use BladeUI\SelfhstIcons\Enums\SelfhstLight;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Guards the generated files in resources/svg and src/Enums, which are synced from upstream.
 */
class IconSetTest extends TestCase
{
    private const SVG_DIRECTORY = __DIR__ . '/../resources/svg';

    private const UNSAFE_ELEMENTS = ['script', 'foreignobject', 'iframe', 'object', 'embed', 'handler', 'listener'];

    #[Test]
    public function the_enums_match_the_icons_exactly()
    {
        $enumValues = array_column([...Selfhst::cases(), ...SelfhstDark::cases(), ...SelfhstLight::cases()], 'value');
        $iconNames = array_map(fn(string $file) => 'selfhst-' . basename($file, '.svg'), $this->iconFiles());

        $this->assertSame([], array_values(array_diff($iconNames, $enumValues)), 'Icons without an enum case');
        $this->assertSame([], array_values(array_diff($enumValues, $iconNames)), 'Enum cases without an icon');
    }

    #[Test]
    public function every_icon_is_a_valid_svg_that_is_safe_to_inline()
    {
        $problems = [];

        foreach ($this->iconFiles() as $file) {
            foreach ($this->problemsIn((string) file_get_contents($file)) as $problem) {
                $problems[] = basename($file) . ': ' . $problem;
            }
        }

        $this->assertSame([], $problems);
    }

    #[Test]
    public function it_detects_unsafe_icons()
    {
        $svg = fn(string $content) => '<svg xmlns="http://www.w3.org/2000/svg">' . $content . '</svg>';

        $this->assertSame([], $this->problemsIn($svg('<path fill="url(#a)"/><use href="#a"/>')));
        $this->assertSame(['not a valid SVG'], $this->problemsIn('<svg><path></svg>'));
        $this->assertSame(['not a valid SVG'], $this->problemsIn('<html/>'));
        $this->assertSame(['contains a doctype'], $this->problemsIn('<!DOCTYPE svg>' . $svg('')));
        $this->assertSame(['contains <script>'], $this->problemsIn($svg('<script>1</script>')));
        $this->assertSame(['contains <foreignObject>'], $this->problemsIn($svg('<foreignObject/>')));
        $this->assertSame(['event handler onload'], $this->problemsIn($svg('<path onload="1"/>')));
        $this->assertSame(['external reference in href'], $this->problemsIn($svg('<a href="javascript:1"/>')));
        $this->assertSame(['external reference in href'], $this->problemsIn($svg('<use href="https://example.com/a.svg#b"/>')));
        $this->assertSame(['external reference in style'], $this->problemsIn($svg('<path style="fill:url(//example.com/a)"/>')));
        $this->assertSame(['external reference in <style>'], $this->problemsIn($svg('<style>@import "//example.com/a.css";</style>')));
    }

    /** @return list<string> */
    private function iconFiles(): array
    {
        $files = glob(self::SVG_DIRECTORY . '/*.svg');

        $this->assertNotEmpty($files);

        return $files;
    }

    /** @return list<string> */
    private function problemsIn(string $contents): array
    {
        $document = new DOMDocument();

        if (! @$document->loadXML($contents, LIBXML_NONET) || $document->documentElement->nodeName !== 'svg') {
            return ['not a valid SVG'];
        }

        $problems = $document->doctype ? ['contains a doctype'] : [];

        foreach ((new DOMXPath($document))->query('//* | //@*') as $node) {
            $name = strtolower($node->localName);
            $isElement = $node->nodeType === XML_ELEMENT_NODE;

            if ($isElement && in_array($name, self::UNSAFE_ELEMENTS, true)) {
                $problems[] = "contains <{$node->nodeName}>";
            }

            if ($isElement && $name === 'style' && $this->cssIsExternal($node->textContent)) {
                $problems[] = 'external reference in <style>';
            }

            if (! $isElement && str_starts_with($name, 'on')) {
                $problems[] = "event handler {$node->nodeName}";
            }

            if (! $isElement && ($this->linkIsExternal($name, $node->nodeValue) || $this->cssIsExternal($node->nodeValue))) {
                $problems[] = "external reference in {$node->nodeName}";
            }
        }

        return $problems;
    }

    private function linkIsExternal(string $attribute, string $value): bool
    {
        return in_array($attribute, ['href', 'src'], true)
            && ! str_starts_with($value, '#')
            && ! preg_match('#^data:image/(png|jpeg|gif|webp);#', $value);
    }

    private function cssIsExternal(string $css): bool
    {
        return preg_match('/@import|url\(\s*["\']?\s*(?!["\'\s#])/i', $css) === 1;
    }
}
