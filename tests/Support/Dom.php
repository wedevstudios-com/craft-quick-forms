<?php

namespace wedevstudios\quickforms\tests\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/**
 * HTML parsed for questions about it.
 */
final class Dom
{
    private DOMXPath $xpath;

    public function __construct(public readonly string $html)
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $this->xpath = new DOMXPath($document);
    }

    /**
     * @return DOMElement[]
     */
    public function all(string $xpath): array
    {
        $nodes = $this->xpath->query($xpath);

        return $nodes === false ? [] : array_values(array_filter(iterator_to_array($nodes), static fn($node) => $node instanceof DOMElement));
    }

    public function one(string $xpath): DOMElement
    {
        $nodes = $this->all($xpath);
        if (count($nodes) !== 1) {
            throw new RuntimeException(count($nodes) . " elements for $xpath in:\n$this->html");
        }

        return $nodes[0];
    }

    /**
     * The element with an ID.
     */
    public function id(string $id): DOMElement
    {
        return $this->one("//*[@id='$id']");
    }

    /**
     * The text of an element, with white space collapsed.
     */
    public static function text(DOMElement $element): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $element->textContent));
    }
}
