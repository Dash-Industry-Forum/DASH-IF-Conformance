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

        $resolvedDocument = new \DOMDocument();
        $resolvedDocument->formatOutput = true;

        //Adopt MPD
        $sourceMpd = $xmlDocument->getElementsByTagName('MPD')->item(0);
        $mpdNode = $resolvedDocument->adoptNode($sourceMpd->cloneNode(false));
        $resolvedDocument->appendChild($mpdNode);


        //Adopt the MPD's children in order, resolving Periods. Every other
        //child (BaseURL, ProgramInformation, ServiceDescription, UTCTiming...)
        //is kept as it is, so an MPD-level BaseURL still applies
        foreach ($sourceMpd->childNodes as $child) {
            if (!($child instanceof \DOMElement)) {
                continue;
            }
            /**
             * @var \DOMElement|false $adopted
             * This actually is a DOMELement, but PHPStan complains if we don't tell it so
             **/
            $adopted = $resolvedDocument->adoptNode($child->cloneNode(true));
            if (!$adopted) {
                continue;
            }
            //By local name and namespace: a prefixed <d:Period> is a Period,
            //an extension's element of the same name is not
            if ($child->localName == 'Period' && $child->namespaceURI == $sourceMpd->namespaceURI) {
                $mpdNode->appendChild($this->resolvePeriod($resolvedDocument, $adopted));
            } else {
                $mpdNode->appendChild($adopted);
            }
        }

        $resolvedPayload = $resolvedDocument->saveXML();
        return $resolvedPayload;
    }
}
