<?php

namespace App\Services;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class KmlRouteFile
{
    public function read(string $content, string $filename, string $kind): array
    {
        $this->check(strlen($content) <= 4194304 && ! str_contains($content, "\0"), 'Use a UTF-8 KML or GeoJSON file up to 4 MB.');
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $routes = [];
        $ignored = 0;
        $vertices = 0;
        if (in_array($extension, ['json', 'geojson'], true)) {
            try {
                $json = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $this->check(false, 'The GeoJSON file is not valid JSON.');
            }
            $this->check(is_array($json) && ($json['type'] ?? '') === 'FeatureCollection' && is_array($json['features'] ?? null), 'Use a GeoJSON FeatureCollection containing route lines.');
            foreach ($json['features'] as $feature) {
                $this->check(is_array($feature) && ($feature['type'] ?? '') === 'Feature' && is_array($feature['geometry'] ?? null), 'Invalid GeoJSON feature.');
                $type = $feature['geometry']['type'] ?? '';
                if (! in_array($type, ['LineString', 'MultiLineString'], true)) {
                    $ignored++;

                    continue;
                }
                $lines = $type === 'LineString' ? [$feature['geometry']['coordinates']] : $feature['geometry']['coordinates'];
                $properties = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
                $imported = $this->route($properties['name'] ?? 'Imported route '.(count($routes) + 1), $lines, $kind === 'auto' ? ($properties['kind'] ?? 'proposed') : $kind, $properties['color'] ?? null, $filename);
                $originalId = $feature['id'] ?? $properties['route_id'] ?? null;
                $imported['id'] = is_string($originalId) && preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D', $originalId) ? $originalId : 'file:'.substr(hash('sha256', $content), 0, 20).':'.count($routes);
                $imported['visible'] = is_bool($properties['visible'] ?? null) ? $properties['visible'] : true;
                $routes[] = $imported;
            }
        } else {
            $this->check($extension === 'kml', 'Import .kml or .geojson files. KMZ archives must be exported as KML first.');
            $this->check(! preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $content), 'KML files containing DTDs or entity declarations are not accepted.');
            $previous = libxml_use_internal_errors(true);
            try {
                $document = new DOMDocument;
                $document->resolveExternals = false;
                $document->substituteEntities = false;
                $valid = $document->loadXML($content, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOBLANKS);
                $this->check($valid && ! $document->doctype && $document->documentElement?->localName === 'kml', 'The file is not a valid KML document.');
                $xpath = new DOMXPath($document);
                foreach ($xpath->query('//*[local-name()="Placemark"]') as $placemark) {
                    $lines = [];
                    foreach ($xpath->query('.//*[local-name()="LineString"]/*[local-name()="coordinates"]', $placemark) as $coordinates) {
                        $line = [];
                        foreach (preg_split('/\s+/u', trim($coordinates->textContent), flags: PREG_SPLIT_NO_EMPTY) as $tuple) {
                            $values = explode(',', $tuple);
                            $this->check(count($values) >= 2 && count($values) <= 3 && is_numeric($values[0]) && is_numeric($values[1]), 'KML route coordinates must use longitude,latitude[,altitude].');
                            $vertices++;
                            $this->check($vertices <= 10000, 'Simplify the file to at most 10,000 vertices.');
                            $line[] = [(float) $values[0], (float) $values[1]];
                        }
                        $lines[] = $line;
                    }
                    if (! $lines) {
                        $ignored++;

                        continue;
                    }
                    $name = $xpath->evaluate('string(./*[local-name()="name"])', $placemark);
                    if (! trim($name)) {
                        $name = $xpath->evaluate('string(.//*[local-name()="SimpleData"][@name="layer"])', $placemark);
                    }
                    $storedKind = $xpath->evaluate('string(.//*[local-name()="Data"][@name="kind"]/*[local-name()="value"])', $placemark);
                    $color = $xpath->evaluate('string(.//*[local-name()="LineStyle"]/*[local-name()="color"])', $placemark);
                    $hex = preg_match('/^[0-9a-fA-F]{8}$/D', $color) ? '#'.substr($color, 6, 2).substr($color, 4, 2).substr($color, 2, 2) : null;
                    $imported = $this->route($name ?: 'Imported route '.(count($routes) + 1), $lines, $kind === 'auto' ? ($storedKind ?: 'proposed') : $kind, $hex, $filename);
                    $originalId = $xpath->evaluate('string(.//*[local-name()="Data"][@name="route_id"]/*[local-name()="value"])', $placemark);
                    $imported['id'] = preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D', $originalId) ? $originalId : 'file:'.substr(hash('sha256', $content), 0, 20).':'.count($routes);
                    $imported['visible'] = trim($xpath->evaluate('string(./*[local-name()="visibility"])', $placemark)) !== '0';
                    $routes[] = $imported;
                    $this->check(count($routes) <= 100, 'A scenario supports at most 100 route placemarks.');
                }
                $ignored += $xpath->query('//*[local-name()="NetworkLink"]')->length;
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
        }
        $this->check(count($routes) > 0, 'No route LineStrings were found in this file.');

        return ['routes' => app(RoutePlanningGeometry::class)->validate($routes), 'warnings' => $ignored ? [$ignored.' non-route items or network links were ignored; remote content was not fetched.'] : []];
    }

    private function route(mixed $name, mixed $lines, mixed $kind, mixed $color, string $filename): array
    {
        $kind = in_array($kind, ['existing', 'proposed'], true) ? $kind : 'proposed';
        $color = is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/D', $color) ? $color : ($kind === 'existing' ? '#1976d2' : '#8757d6');

        return ['id' => (string) Str::uuid(), 'name' => is_string($name) ? mb_substr(trim($name), 0, 160) : 'Imported route', 'kind' => $kind, 'color' => $color, 'visible' => true, 'source' => mb_substr(basename($filename), 0, 250), 'lines' => $lines];
    }

    public function write(array $routes, string $name): string
    {
        $routes = app(RoutePlanningGeometry::class)->validate($routes);
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;
        $root = $document->appendChild($document->createElementNS('http://www.opengis.net/kml/2.2', 'kml'));
        $container = $root->appendChild($document->createElement('Document'));
        $container->appendChild($document->createElement('name'))->appendChild($document->createTextNode($name));
        $container->appendChild($document->createElement('description'))->appendChild($document->createTextNode('Planning scenario only. Proposed routes are not approved routes or HH-OD demand forecasts.'));
        foreach ($routes as $route) {
            $placemark = $container->appendChild($document->createElement('Placemark'));
            $placemark->appendChild($document->createElement('name'))->appendChild($document->createTextNode($route['name']));
            $placemark->appendChild($document->createElement('visibility', $route['visible'] ? '1' : '0'));
            $extended = $placemark->appendChild($document->createElement('ExtendedData'));
            foreach (['kind' => $route['kind'], 'route_id' => $route['id']] as $key => $value) {
                $data = $extended->appendChild($document->createElement('Data'));
                $data->setAttribute('name', $key);
                $data->appendChild($document->createElement('value'))->appendChild($document->createTextNode($value));
            }
            $style = $placemark->appendChild($document->createElement('Style'));
            $lineStyle = $style->appendChild($document->createElement('LineStyle'));
            $color = substr($route['color'], 1);
            $lineStyle->appendChild($document->createElement('color', 'ff'.substr($color, 4, 2).substr($color, 2, 2).substr($color, 0, 2)));
            $lineStyle->appendChild($document->createElement('width', '4'));
            $multi = $placemark->appendChild($document->createElement('MultiGeometry'));
            foreach ($route['lines'] as $line) {
                $element = $multi->appendChild($document->createElement('LineString'));
                $element->appendChild($document->createElement('tessellate', '1'));
                $element->appendChild($document->createElement('coordinates', implode(' ', array_map(fn (array $point): string => sprintf('%.8F,%.8F,0', $point[0], $point[1]), $line))));
            }
        }

        return $document->saveXML();
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['file' => $message]);
        }
    }
}
