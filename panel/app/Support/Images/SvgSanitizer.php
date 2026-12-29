<?php

declare(strict_types=1);

namespace App\Support\Images;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Keeps only what draws a picture in an uploaded SVG (docs/adr/0114): shapes,
 * text, gradients and masks with their presentation attributes. Scripts,
 * event handlers, foreignObject, animations, embedded images, links and
 * everything else that is not listed here is left out. References may only
 * point inside the file.
 */
final class SvgSanitizer
{
    private const string SVG = 'http://www.w3.org/2000/svg';

    private const string XLINK = 'http://www.w3.org/1999/xlink';

    private const int MAX_NODES = 5000;

    private const int MAX_DEPTH = 50;

    private const array ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'linearGradient', 'radialGradient', 'stop', 'clipPath', 'mask', 'pattern', 'style',
    ];

    private const array ATTRIBUTES = [
        'id', 'class', 'style', 'viewBox', 'width', 'height', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'dx', 'dy', 'd', 'points',
        'transform', 'preserveAspectRatio', 'role', 'version', 'offset', 'pathLength', 'gradientUnits', 'gradientTransform', 'spreadMethod',
        'clipPathUnits', 'maskUnits', 'maskContentUnits', 'patternUnits', 'patternContentUnits', 'patternTransform',
        'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-opacity', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit',
        'stroke-dasharray', 'stroke-dashoffset', 'color', 'opacity', 'clip-path', 'clip-rule', 'mask', 'stop-color', 'stop-opacity', 'display', 'visibility',
        'vector-effect', 'paint-order', 'shape-rendering', 'font-family', 'font-size', 'font-weight', 'font-style', 'text-anchor', 'letter-spacing',
    ];

    private int $nodes = 0;

    /** The drawing alone, or null when the file is no usable SVG. */
    public static function clean(string $bytes): ?string
    {
        if ($bytes === '' || ! mb_check_encoding($bytes, 'UTF-8')) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);

        try {
            $source = new DOMDocument;
            // Neither entities nor a DTD are loaded or expanded.
            if (! $source->loadXML($bytes, LIBXML_NONET) || ! $source->documentElement instanceof DOMElement) {
                return null;
            }
            $root = $source->documentElement;
            if ($root->localName !== 'svg' || $root->namespaceURI !== self::SVG) {
                return null;
            }
            $target = new DOMDocument('1.0', 'UTF-8');
            $copy = (new self)->copy($root, $target, 0);
            if ($copy === null || $copy->getElementsByTagName('*')->length === 0) {
                return null;
            }
            $target->appendChild($copy);
            $xml = $target->saveXML($copy);

            return $xml === false ? null : $xml."\n";
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function copy(DOMElement $element, DOMDocument $target, int $depth): ?DOMElement
    {
        if (++$this->nodes > self::MAX_NODES || $depth > self::MAX_DEPTH
            || $element->namespaceURI !== self::SVG || ! in_array($element->localName, self::ELEMENTS, true)) {
            return null;
        }
        $copy = $target->createElementNS(self::SVG, (string) $element->localName);

        foreach ($element->attributes as $attribute) {
            $value = trim($attribute->value);
            if ($attribute->localName === 'href' && in_array($attribute->namespaceURI, [null, '', self::XLINK], true)) {
                if (preg_match('/\A#[\w.:-]+\z/', $value) === 1) {
                    $copy->setAttribute('href', $value);
                }
            } elseif ((string) $attribute->namespaceURI === '' && in_array($attribute->localName, self::ATTRIBUTES, true) && self::safeStyle($value)) {
                $copy->setAttribute((string) $attribute->localName, $value);
            }
        }

        if ($element->localName === 'style') {
            if (! self::safeStyle($element->textContent)) {
                return null;
            }
            $copy->appendChild($target->createTextNode($element->textContent));

            return $copy;
        }

        foreach ($element->childNodes as $child) {
            $kept = $this->child($child, $target, $depth);
            if ($kept !== null) {
                $copy->appendChild($kept);
            }
        }

        return $copy;
    }

    private function child(DOMNode $child, DOMDocument $target, int $depth): ?DOMNode
    {
        return match (true) {
            $child instanceof DOMElement => $this->copy($child, $target, $depth + 1),
            // Comments, processing instructions and entities stay behind.
            $child instanceof DOMText => $target->createTextNode($child->data),
            default => null,
        };
    }

    /** No imports, escapes or scripts, and url() only for a part of the file itself. */
    private static function safeStyle(string $css): bool
    {
        return preg_match('/[@\\\\<]|\/\*|expression|javascript:|image-set|src\s*\(/i', $css) === 0
            && preg_match('/url\s*\((?!\s*["\']?#)/i', $css) === 0;
    }
}
