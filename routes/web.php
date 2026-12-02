<?php

use App\Http\Controllers\AdminAccountController;
use App\Http\Controllers\AdminUserRoleController;
use App\Http\Controllers\ApplicationReviewController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ComplaintController;
use App\Http\Controllers\CooperativeAccountChangeController;
use App\Http\Controllers\FranchiseApplicationController;
use App\Http\Controllers\GisRouteController;
use App\Http\Controllers\InspectionBookingController;
use App\Http\Controllers\OperationalUnitRequestController;
use App\Http\Controllers\PaymentOrderController;
use App\Http\Controllers\ProfilePhotoController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\RoutePlanningController;
use App\Http\Controllers\SpecialPermitCompletionController;
use App\Http\Controllers\TravelDemandController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::prefix('api')->group(function (): void {
    Route::get('/public/complaints/{reference}/resolution-documents/{document}', [ComplaintController::class, 'resolutionDocument'])->middleware('throttle:60,1,resolution-view:');
    Route::post('/public/complaints', [ComplaintController::class, 'store'])->middleware('throttle:10,1,complaint-submit:');
    Route::post('/public/complaints/track', [ComplaintController::class, 'track'])->middleware('throttle:30,1,complaint-track:');
    Route::get('/public/route-maps', [GisRouteController::class, 'publishedIndex']);
    Route::get('/public/route-maps/{catalog}/{code}/image/{revision}', [GisRouteController::class, 'publishedImage']);
    Route::get('/public/route-maps/{catalog}/{code}', [GisRouteController::class, 'published']);
    Route::get('/public/scenario-map', [RoutePlanningController::class, 'publicMap']);
    Route::get('/public/transport-routes', [FranchiseApplicationController::class, 'publicTransportRoutes']);
    Route::get('/auth/csrf', [AuthController::class, 'csrf']);
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:6,1');
    Route::post('/auth/registration/documents', [AuthController::class, 'replaceRegistrationDocuments'])->middleware('throttle:6,1');
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:3,1');
    Route::middleware('auth')->group(function (): void {
        Route::get('/franchise/applications/{reference}/completion-files/{file}', [SpecialPermitCompletionController::class, 'document'])->whereNumber('file')->middleware('role:client,admin');
        Route::post('/franchise/applications/{reference}/completion-files/{type}', [SpecialPermitCompletionController::class, 'upload'])->middleware(['role:client,admin', 'throttle:20,1,permit-files:']);
        Route::get('/account-photos/{user}/{version}', [ProfilePhotoController::class, 'show'])->middleware('role:client,admin,inspector,evaluator,pacd');
        Route::post('/auth/profile-photo', [ProfilePhotoController::class, 'store'])->middleware(['role:admin,inspector,evaluator,pacd', 'throttle:20,1,profile-photo:']);
        Route::delete('/auth/profile-photo', [ProfilePhotoController::class, 'destroy'])->middleware(['role:admin,inspector,evaluator,pacd', 'throttle:20,1,profile-photo:']);
        Route::middleware('role:client,admin,evaluator')->prefix('payment-orders')->group(function (): void {
            Route::get('/options', [PaymentOrderController::class, 'options']);
            Route::get('/', [PaymentOrderController::class, 'index']);
            Route::post('/', [PaymentOrderController::class, 'store'])->middleware('throttle:10,1,payment-order-request:');
            Route::get('/{order:reference}', [PaymentOrderController::class, 'show']);
            Route::patch('/{order:reference}', [PaymentOrderController::class, 'update'])->middleware('throttle:30,1,payment-order-review:');
            Route::post('/{order:reference}/documents', [PaymentOrderController::class, 'documents'])->middleware('throttle:20,1,payment-order-documents:');
            Route::post('/{order:reference}/receipt', [PaymentOrderController::class, 'receipt'])->middleware('throttle:20,1,payment-order-receipts:');
            Route::get('/{order:reference}/documents/{file}', [PaymentOrderController::class, 'document']);
            Route::get('/{order:reference}/print', [PaymentOrderController::class, 'print']);
        });
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::patch('/auth/profile', [AuthController::class, 'updateProfile'])->middleware(['role:admin,inspector,evaluator,pacd', 'throttle:20,1,profile-update:']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/account-change-documents/{user}/{change}/{type}', [CooperativeAccountChangeController::class, 'document'])->middleware('role:client,admin');
        Route::post('/client/account/change-request', [CooperativeAccountChangeController::class, 'store'])->middleware(['role:client', 'throttle:10,1,account-change:']);
        Route::get('/client/account', [AuthController::class, 'me'])->middleware('role:client');
        Route::middleware('role:client')->group(function (): void {
            Route::post('/franchise/applications/{application:reference}/compliance', [ApplicationReviewController::class, 'comply'])->middleware('throttle:20,1,application-compliance:');
            Route::get('/inspection/availability', [InspectionBookingController::class, 'availability']);
            Route::get('/inspection/options', [InspectionBookingController::class, 'options']);
            Route::post('/inspection/bookings/{reference}/reinspection', [InspectionBookingController::class, 'reinspection'])->middleware('throttle:15,1,inspection-reinspection:');
            Route::post('/inspection/bookings', [InspectionBookingController::class, 'store'])->middleware('throttle:15,1');
            Route::get('/franchise/drafts', [FranchiseApplicationController::class, 'drafts']);
            Route::get('/franchise/drafts/{type}', [FranchiseApplicationController::class, 'draft']);
            Route::put('/franchise/drafts/{type}', [FranchiseApplicationController::class, 'saveDraft'])->middleware('throttle:120,1,franchise-drafts:');
            Route::post('/franchise/documents/{uuid}/respond', [FranchiseApplicationController::class, 'respondDocument'])->middleware('throttle:30,1,franchise-responses:');
            Route::post('/franchise/uploads', [FranchiseApplicationController::class, 'upload'])->middleware('throttle:150,1,franchise-uploads:');
            Route::post('/franchise/applications', [FranchiseApplicationController::class, 'store'])->middleware('throttle:15,1,franchise-submissions:');
        });
        Route::middleware('role:client,admin,inspector')->group(function (): void {
            Route::get('/inspection/bookings', [InspectionBookingController::class, 'index']);
            Route::get('/inspection/bookings/{reference}/documents/{key}', [InspectionBookingController::class, 'document']);
        });
        Route::middleware('role:client,admin,evaluator')->group(function (): void {
            Route::get('/franchise/routes', [FranchiseApplicationController::class, 'routes']);
            Route::get('/special-permit/routes', [FranchiseApplicationController::class, 'specialPermitRoutes']);
            Route::get('/franchise/applications', [FranchiseApplicationController::class, 'index']);
            Route::get('/franchise/applications/{reference}', [FranchiseApplicationController::class, 'show']);
            Route::get('/franchise/documents/{uuid}', [FranchiseApplicationController::class, 'document']);
            Route::get('/franchise/documents/{uuid}/versions/{version}', [FranchiseApplicationController::class, 'documentVersion']);
        });
        Route::middleware('role:pacd')->prefix('pacd')->group(function (): void {
            Route::get('/complaints', [ComplaintController::class, 'index']);
            Route::get('/complaints/{reference}/identity-document', [ComplaintController::class, 'identityDocument']);
            Route::patch('/complaints/{reference}/identity-verification', [ComplaintController::class, 'verifyIdentity'])->middleware('throttle:60,1,complaint-identity:');
            Route::get('/complaints/{reference}/photos/{index}', [ComplaintController::class, 'photo'])->whereNumber('index');
            Route::patch('/complaints/{reference}', [ComplaintController::class, 'update'])->middleware('throttle:60,1,pacd-actions:');
            Route::patch('/password', [AuthController::class, 'changePassword'])->middleware('throttle:6,1,pacd-password:');
        });
        Route::middleware('role:admin')->prefix('admin')->group(function (): void {
            Route::get('/travel-demand', [TravelDemandController::class, 'index']);
            Route::post('/travel-demand/import', [TravelDemandController::class, 'import'])->middleware('throttle:20,1');
            Route::get('/reports/franchise', [ReportsController::class, 'index']);
            Route::get('/reports/franchise/export', [ReportsController::class, 'export'])->middleware('throttle:10,1,report-export:');
            Route::patch('/unit-change-requests/{change}', [OperationalUnitRequestController::class, 'update'])->whereNumber('change')->middleware('throttle:30,1,unit-request-review:');
            Route::put('/transport-routes/{code}/units/{unit}', [FranchiseApplicationController::class, 'saveExistingRouteUnit'])->whereNumber('unit')->middleware('throttle:60,1');
            Route::delete('/transport-routes/{code}/units/{unit}', [FranchiseApplicationController::class, 'deleteExistingRouteUnit'])->whereNumber('unit')->middleware('throttle:60,1');
            Route::post('/applications/{application}/units', [FranchiseApplicationController::class, 'addUnit'])->middleware('throttle:30,1,franchise-unit-add:');
            Route::post('/roles', [AdminUserRoleController::class, 'store'])->middleware('throttle:30,1,role-create:');
            Route::get('/users', [AdminUserRoleController::class, 'index']);
            Route::post('/users', [AdminUserRoleController::class, 'createUser'])->middleware('throttle:30,1,staff-create:');
            Route::patch('/users/{user}/role', [AdminUserRoleController::class, 'update'])->middleware('throttle:30,1,user-roles:');
            Route::get('/complaints', [ComplaintController::class, 'index']);
            Route::get('/complaints/{reference}/identity-document', [ComplaintController::class, 'identityDocument']);
            Route::patch('/complaints/{reference}/identity-verification', [ComplaintController::class, 'verifyIdentity'])->middleware('throttle:60,1,complaint-identity:');
            Route::get('/complaints/{reference}/photos/{index}', [ComplaintController::class, 'photo'])->whereNumber('index');
            Route::patch('/complaints/{reference}', [ComplaintController::class, 'update']);
            Route::patch('/transport-routes/{code}/status', [FranchiseApplicationController::class, 'updateRouteStatus'])->middleware('throttle:60,1');
            Route::patch('/transport-routes/{code}/authorized-units', [FranchiseApplicationController::class, 'updateAuthorizedUnits'])->middleware('throttle:60,1');
            Route::patch('/transport-routes/{code}/operational-unit-limit', [FranchiseApplicationController::class, 'updateOperationalUnitLimit'])->middleware('throttle:60,1');
            Route::get('/planning/scenarios', [RoutePlanningController::class, 'index']);
            Route::post('/planning/scenarios', [RoutePlanningController::class, 'store'])->middleware('throttle:30,1');
            Route::get('/planning/scenarios/{scenario}', [RoutePlanningController::class, 'show'])->whereNumber('scenario');
            Route::put('/planning/scenarios/{scenario}', [RoutePlanningController::class, 'update'])->whereNumber('scenario')->middleware('throttle:60,1');
            Route::post('/planning/import', [RoutePlanningController::class, 'import'])->middleware('throttle:20,1');
            Route::post('/planning/compare', [RoutePlanningController::class, 'compare'])->middleware('throttle:30,1');
            Route::post('/planning/export', [RoutePlanningController::class, 'export'])->middleware('throttle:30,1');
            Route::get('/planning/published-routes', [RoutePlanningController::class, 'publishedRoutes']);
            Route::get('/gis/routes', [GisRouteController::class, 'index']);
            Route::post('/gis/uploads', [GisRouteController::class, 'upload'])->middleware('throttle:20,1');
            Route::get('/gis/maps/{map}', [GisRouteController::class, 'show']);
            Route::put('/gis/maps/{map}', [GisRouteController::class, 'save'])->middleware('throttle:60,1');
            Route::post('/gis/maps/{map}/actions', [GisRouteController::class, 'action'])->middleware('throttle:30,1');
            Route::get('/gis/maps/{map}/revisions/{revision}', [GisRouteController::class, 'revision']);
            Route::get('/gis/maps/{map}/revisions/{revision}/preview', [GisRouteController::class, 'preview']);
            Route::get('/gis/maps/{map}/revisions/{revision}/image', [GisRouteController::class, 'image']);
            Route::patch('/accounts/{user}/change-request', [CooperativeAccountChangeController::class, 'review'])->middleware('throttle:30,1,account-change-review:');
            Route::get('/accounts', [AdminAccountController::class, 'index']);
            Route::patch('/accounts/{user}', [AdminAccountController::class, 'update']);
            Route::patch('/accounts/{user}/documents/{type}', [AdminAccountController::class, 'reviewDocument']);
            Route::get('/accounts/{user}/documents/{type}', [AdminAccountController::class, 'document']);
        });
        Route::middleware('role:admin,inspector')->prefix('admin')->group(function (): void {
            Route::patch('/inspection/bookings/{reference}', [InspectionBookingController::class, 'update']);
        });
        Route::middleware('role:admin,evaluator')->prefix('admin')->group(function (): void {
            Route::get('/unit-change-requests', [OperationalUnitRequestController::class, 'index']);
            Route::post('/transport-routes/{code}/units/{unit}/requests', [OperationalUnitRequestController::class, 'store'])->whereNumber('unit')->middleware('throttle:30,1,unit-request-create:');
            Route::get('/transport-routes/{code}/units', [FranchiseApplicationController::class, 'existingRouteUnits']);
            Route::post('/transport-routes/{code}/units', [FranchiseApplicationController::class, 'saveExistingRouteUnit'])->middleware('throttle:60,1');
            Route::patch('/applications/{application}/review-workflow', [ApplicationReviewController::class, 'update'])->middleware('throttle:30,1,application-review:');
            Route::patch('/applications/{application}/processing-stage', [FranchiseApplicationController::class, 'updateProcessingStage'])->middleware('throttle:60,1,permit-processing:');
            Route::patch('/applications/{application}', [FranchiseApplicationController::class, 'update']);
            Route::patch('/franchise-documents/{uuid}', [FranchiseApplicationController::class, 'reviewDocument']);
        });
        Route::middleware('role:admin,inspector,evaluator')->prefix('admin')->group(function (): void {
            Route::patch('/password', [AuthController::class, 'changePassword'])->middleware('throttle:6,1');
        });
    });
});
