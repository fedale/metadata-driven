<?php

declare(strict_types=1);

namespace App\Module\Preference\Infrastructure;

/**
 * An SVG kept to what draws a still picture: only the elements and the attributes listed here
 * stay, and nothing that leads out of the file. No script, no event handler, no link, no foreign
 * markup, no animation (it can set a link's address), no document type (its entities).
 *
 * A picture that is not well-formed XML, or that declares entities, is refused rather than mended.
 */
final class SvgSanitizer
{
    private const string SVG = 'http://www.w3.org/2000/svg';
    private const string XLINK = 'http://www.w3.org/1999/xlink';
    private const string XML = 'http://www.w3.org/XML/1998/namespace';

    /** The elements of SVG 1.1 and 2 that draw, or describe how to. */
    private const array ELEMENTS = [
        // Structure
        'svg', 'g', 'defs', 'symbol', 'use', 'switch', 'title', 'desc', 'style',
        // Shapes, texts, pictures
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textPath', 'image',
        // Paint
        'linearGradient', 'radialGradient', 'stop', 'pattern', 'clipPath', 'mask', 'marker', 'filter',
        'feBlend', 'feColorMatrix', 'feComponentTransfer', 'feComposite', 'feConvolveMatrix', 'feDiffuseLighting',
        'feDisplacementMap', 'feDistantLight', 'feDropShadow', 'feFlood', 'feFuncA', 'feFuncB', 'feFuncG', 'feFuncR',
        'feGaussianBlur', 'feMerge', 'feMergeNode', 'feMorphology', 'feOffset', 'fePointLight', 'feSpecularLighting',
        'feSpotLight', 'feTile', 'feTurbulence',
    ];

    private const array ATTRIBUTES = [
        'id', 'class', 'style', 'lang', 'role', 'version', 'media', 'type', 'requiredExtensions', 'systemLanguage',
        // Geometry
        'viewBox', 'preserveAspectRatio', 'width', 'height', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'cx', 'cy', 'r', 'rx', 'ry',
        'fx', 'fy', 'fr', 'd', 'points', 'pathLength', 'transform', 'transform-origin', 'dx', 'dy', 'rotate',
        'textLength', 'lengthAdjust', 'startOffset', 'method', 'spacing', 'side',
        // Paint servers, clips, masks, markers
        'gradientUnits', 'gradientTransform', 'spreadMethod', 'offset', 'patternUnits', 'patternContentUnits', 'patternTransform',
        'clipPathUnits', 'maskUnits', 'maskContentUnits', 'markerUnits', 'markerWidth', 'markerHeight', 'refX', 'refY', 'orient',
        // Filters
        'filterUnits', 'primitiveUnits', 'in', 'in2', 'result', 'mode', 'values', 'operator', 'k1', 'k2', 'k3', 'k4', 'order',
        'kernelMatrix', 'divisor', 'bias', 'targetX', 'targetY', 'edgeMode', 'preserveAlpha', 'surfaceScale', 'diffuseConstant',
        'specularConstant', 'specularExponent', 'limitingConeAngle', 'azimuth', 'elevation', 'pointsAtX', 'pointsAtY', 'pointsAtZ', 'z',
        'scale', 'xChannelSelector', 'yChannelSelector', 'stdDeviation', 'radius', 'baseFrequency', 'numOctaves', 'seed',
        'stitchTiles', 'tableValues', 'slope', 'intercept', 'amplitude', 'exponent',
        // Presentation
        'alignment-baseline', 'baseline-shift', 'clip', 'clip-path', 'clip-rule', 'color', 'color-interpolation',
        'color-interpolation-filters', 'color-rendering', 'direction', 'display', 'dominant-baseline', 'enable-background', 'fill',
        'fill-opacity', 'fill-rule', 'filter', 'flood-color', 'flood-opacity', 'font', 'font-family', 'font-size', 'font-size-adjust',
        'font-stretch', 'font-style', 'font-variant', 'font-weight', 'image-rendering', 'isolation', 'kerning', 'letter-spacing',
        'lighting-color', 'marker', 'marker-end', 'marker-mid', 'marker-start', 'mask', 'mask-type', 'mix-blend-mode', 'opacity',
        'overflow', 'paint-order', 'shape-rendering', 'stop-color', 'stop-opacity', 'stroke', 'stroke-dasharray', 'stroke-dashoffset',
        'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-opacity', 'stroke-width', 'text-anchor', 'text-decoration',
        'text-rendering', 'unicode-bidi', 'vector-effect', 'visibility', 'word-spacing', 'writing-mode',
    ];

    /** A place in the same file. */
    private const string FRAGMENT = '/^#[^\s"\'()<>\\\\]+$/D';

    private const string EMBEDDED_PICTURE = '#^data:image/(?:png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=\s]+$#Di';

    /**
     * The picture without what may not stay; null when it is no SVG, or one that is refused.
     */
    public function sanitize(string $markup): ?string
    {
        $document = new \DOMDocument();
        $internal = libxml_use_internal_errors(true);
        try {
            // No LIBXML_NOENT and no LIBXML_DTDLOAD: no entity is replaced, nothing is fetched.
            $loaded = '' !== trim($markup) && $document->loadXML(trim($markup), \LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internal);
        }
        $root = $document->documentElement;
        if (!$loaded || null === $root || self::SVG !== $root->namespaceURI || 'svg' !== $root->localName) {
            return null;
        }
        // The document type of an editor's export is harmless and dropped; one declaring its own is not.
        if (null !== $document->doctype?->internalSubset) {
            return null;
        }
        $this->clean($root);
        $this->removeNestedUses($document);

        // The root alone: no document type, no processing instruction (an external style sheet).
        $clean = $document->saveXML($root);

        return false === $clean ? null : $clean;
    }

    private function clean(\DOMElement $element): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            if (!$this->allows($element, $attribute)) {
                $element->removeAttributeNode($attribute);
            }
        }
        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof \DOMElement) {
                if (self::SVG === $child->namespaceURI && \in_array($child->localName, self::ELEMENTS, true)
                    && ('style' !== $child->localName || self::isSheetSafe($child))) {
                    $this->clean($child);
                    continue;
                }
            } elseif ($child instanceof \DOMText) {
                // A CDATA section too, which a style sheet is often written in.
                continue;
            }
            $element->removeChild($child);
        }
    }

    private function allows(\DOMElement $element, \DOMAttr $attribute): bool
    {
        $name = (string) $attribute->localName;
        $value = trim($attribute->value);
        if ('href' === $name && \in_array($attribute->namespaceURI, [null, self::XLINK], true)) {
            return 1 === preg_match(self::FRAGMENT, $value)
                || ('image' === $element->localName && 1 === preg_match(self::EMBEDDED_PICTURE, $value));
        }
        if (self::XML === $attribute->namespaceURI) {
            return \in_array($name, ['space', 'lang'], true);
        }

        return null === $attribute->namespaceURI && \in_array($name, self::ATTRIBUTES, true) && self::isStyleSafe($value, false);
    }

    /**
     * A browser joins the texts of a style sheet and skips the elements between them: those go first, so
     * that what is looked at is what it reads.
     */
    private static function isSheetSafe(\DOMElement $style): bool
    {
        foreach (iterator_to_array($style->childNodes) as $child) {
            if (!$child instanceof \DOMText) {
                $style->removeChild($child);
            }
        }

        return self::isStyleSafe($style->textContent, true);
    }

    /**
     * Whether a style, or an attribute's value, names nothing out of the file: a url() leads to a place in
     * it only. Escaped letters could spell anything, so a backslash is refused.
     */
    private static function isStyleSafe(string $style, bool $sheet): bool
    {
        // As it is, and without its comments, which may stand between the parts of a rule. Never without
        // them only: "/*" in a quoted text starts no comment, and would hide what follows it. An
        // expression that fails (null, false) is no proof: the style is refused.
        foreach ([$style, preg_replace('#/\*.*?\*/#s', ' ', $style)] as $read) {
            $read = null === $read ? null : preg_replace('/\burl\(\s*(["\']?)#[^\s"\'()<>\\\\]+\1\s*\)/i', ' ', $read);
            if (null === $read || 0 !== preg_match('/\\\\|(?:url|src|image|image-set|cross-fade|element|expression)\s*\(|[a-z]+script\s*:|behavior\s*:|-moz-binding/i', $read)) {
                return false;
            }
            // The media queries are the only rule of this kind kept: @import and @font-face fetch.
            if ($sheet && 0 !== preg_match('/@(?!media\b)/i', $read)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A copy (<use>) of what holds copies multiplies at each level, a few lines drawing billions of
     * shapes: only one level stays.
     */
    private function removeNestedUses(\DOMDocument $document): void
    {
        $uses = iterator_to_array($document->getElementsByTagNameNS(self::SVG, 'use'));
        $holding = [];
        foreach ($uses as $use) {
            for ($node = $use; $node instanceof \DOMElement; $node = $node->parentNode) {
                if ('' !== $node->getAttribute('id')) {
                    $holding['#'.$node->getAttribute('id')] = true;
                }
            }
        }
        foreach ($uses as $use) {
            $target = trim($use->getAttribute('href') ?: $use->getAttributeNS(self::XLINK, 'href'));
            // A browser looks for the id as it is written, then with its %62 decoded.
            if (isset($holding[$target]) || isset($holding[rawurldecode($target)])) {
                $use->parentNode?->removeChild($use);
            }
        }
    }
}
