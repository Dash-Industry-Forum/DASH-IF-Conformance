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

    private function resolvePeriod(\DOMDocument $parent, \DOMElement $adoptedNode): \DOMNode
    {
        $href = $adoptedNode->getAttribute('xlink:href');
        if ($href == '') {
            return $adoptedNode;
        }

        $xlinkContents = file_get_contents($href);

        $xlinkDocument = new \DOMDocument();
        $xlinkDocument->loadXML($xlinkContents);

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

        $xmlDocument = new \DOMDocument();
        $xmlDocument->loadXML($manifest);

        //Resolve the Periods in place. Everything else stays as it was: the
        //MPD's other children (BaseURL, ProgramInformation, UTCTiming...) and
        //its text, so the schema check still sees them, and the DOCTYPE, so
        //an internal entity used in the manifest stays defined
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

        $resolvedPayload = $xmlDocument->saveXML();
        return $resolvedPayload;
    }
}
