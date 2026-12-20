<?php

namespace App\Services\Manifest;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Cache;
use App\Interfaces\Module;
use App\Services\MPDCache;
use App\Services\ModuleReporter;
use App\Services\Reporter\SubReporter;
use App\Services\Reporter\Context as ReporterContext;
use App\Services\Reporter\TestCase;
use Illuminate\Support\Facades\Log;

class XLink
{
    public function __construct()
    {
    }

    /**
     * Parse a manifest, or a document an xlink points to, with its internal
     * entities expanded and its DOCTYPE dropped. The resolved manifest is
     * read again by libxml (schema check) and by Saxon (Schematron), which
     * would meet entity references they cannot resolve, and Saxon fetches
     * an external DTD even when it does not validate. Nothing outside the
     * document is loaded: every external DTD or entity reads as empty.
     **/
    private function parseWithoutDoctype(string $xml): \DOMDocument
    {
        $loader = libxml_get_external_entity_loader();
        libxml_set_external_entity_loader(static function () {
            return fopen('php://memory', 'r');
        });
        try {
            $document = new \DOMDocument();
            $document->loadXML($xml, LIBXML_NOENT);
        } finally {
            libxml_set_external_entity_loader($loader);
        }
        if ($document->doctype) {
            $document->removeChild($document->doctype);
        }
        return $document;
    }

    private function resolvePeriod(\DOMDocument $parent, \DOMElement $adoptedNode): \DOMNode
    {
        $href = $adoptedNode->getAttribute('xlink:href');
        if ($href == '') {
            return $adoptedNode;
        }

        $xlinkContents = file_get_contents($href);

        $xlinkDocument = $this->parseWithoutDoctype($xlinkContents);

        if ($xlinkDocument->childNodes->length != 1) {
            return $adoptedNode;
        }
        if ($xlinkDocument->firstElementChild->nodeName != "Period") {
            return $adoptedNode;
        }


        return $parent->adoptNode($xlinkDocument->firstElementChild->cloneNode(true));
    }

    public function resolveAndValidate(string $manifest): string
    {
        //TODO: Implement xlink resolution on elements other than Period
        $mpdCache = app(MPDCache::class);

        $xmlDocument = $this->parseWithoutDoctype($manifest);

        //Resolve the Periods in place. Everything else stays as it was: the
        //MPD's other children (BaseURL, ProgramInformation, UTCTiming...) and
        //its text, so the schema check still sees them
        $mpd = $xmlDocument->getElementsByTagName('MPD')->item(0);
        foreach (iterator_to_array($mpd->childNodes) as $child) {
            //By local name and namespace: a prefixed <d:Period> is a Period,
            //an extension's element of the same name is not
            if (
                $child instanceof \DOMElement &&
                $child->localName == 'Period' &&
                $child->namespaceURI == $mpd->namespaceURI
            ) {
                $resolved = $this->resolvePeriod($xmlDocument, $child);
                if ($resolved !== $child) {
                    $mpd->replaceChild($resolved, $child);
                }
            }
        }

        //Written as UTF-8 whatever the manifest declared: a Period an xlink
        //brings in may hold characters the declared encoding cannot write,
        //in a name or a CDATA section, where no character reference can
        //stand in for them
        $xmlDocument->encoding = 'UTF-8';
        $resolvedPayload = $xmlDocument->saveXML();
        return $resolvedPayload;
    }
}
