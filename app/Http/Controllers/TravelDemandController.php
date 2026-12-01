<?php

namespace App\Http\Controllers;

use App\Services\KmlRouteFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TravelDemandController extends Controller
{
    public function index(KmlRouteFile $files): JsonResponse
    {
        $snapshot = json_decode(file_get_contents(database_path('data/butuan-travel-demand.json')), true, 512, JSON_THROW_ON_ERROR);
        $routes = $files->read(file_get_contents(database_path('data/butuan-intra-city-puj-routes.kml')), 'Butuan Intra-City PUJ Routes.kml', 'existing');
        $snapshot['pujRoutes'] = $routes['routes'];

        return response()->json($snapshot)->header('Cache-Control', 'no-store, private');
    }

    public function import(Request $request, KmlRouteFile $files): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:4096']]);
        $file = $request->file('file');
        abort_unless(strtolower($file->getClientOriginalExtension()) === 'kml', 422, 'Choose a .kml route file.');

        return response()->json($files->read($file->get(), $file->getClientOriginalName(), 'existing'))
            ->header('Cache-Control', 'no-store, private');
    }
}
