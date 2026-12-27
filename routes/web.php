<?php
declare(strict_types=1);

return static function (Router $router, array $app): void {
    $router->get('/', 'HomeController@index');
    $router->get('/login', 'AuthController@login');
    $router->post('/login', 'AuthController@submitLogin');
    $router->get('/staff/activate', 'StaffActivationController@show');
    $router->post('/staff/activate', 'StaffActivationController@submit');
    $router->post('/logout', 'AuthController@logout');

    $router->get('/register', 'RegistrationController@index');
    $router->get('/register/staff', 'StaffApplicationController@show');
    $router->post('/register/staff', 'StaffApplicationController@submit');
    $router->get('/register/public', 'RegistrationController@publicForm');
    $router->post('/register/public', 'RegistrationController@submitPublic');
    $router->get('/register/recycler', 'RegistrationController@recyclerForm');
    $router->post('/register/recycler', 'RegistrationController@submitRecycler');
    $router->get('/register/recycler/pending', 'RegistrationController@recyclerPending');

    $router->get('/verify-mobile', 'MobileVerificationController@show');
    $router->post('/verify-mobile', 'MobileVerificationController@verify');
    $router->post('/verify-mobile/resend', 'MobileVerificationController@resend');

    foreach ($app['roles'] ?? [] as $role) {
        if (!isset($role['route_prefix'], $role['controller'])) {
            continue;
        }

        $router->get(
            rtrim((string) $role['route_prefix'], '/') . '/dashboard',
            $role['controller'] . '@dashboard'
        );
    }

    $router->group('/officer', static function (Router $router): void {
        $router->get('/campaigns', 'MunicipalOfficerController@campaigns');
        $router->post('/campaigns', 'MunicipalOfficerController@storeCampaign');
        $router->get('/area-schedules', 'MunicipalOfficerController@areaSchedules');
        $router->post('/area-schedules', 'MunicipalOfficerController@storeAreaSchedule');
        $router->get('/area-schedules/{id}', 'MunicipalOfficerController@showAreaSchedule');
        $router->post('/area-schedules/{id}/update', 'MunicipalOfficerController@updateAreaSchedule');
        $router->post('/area-schedules/{id}/delete', 'MunicipalOfficerController@deleteAreaSchedule');
        $router->get('/flagged-requests', 'MunicipalOfficerController@flaggedRequests');
        $router->post('/flagged-requests/{id}/review', 'MunicipalOfficerController@reviewFlaggedRequest');
        $router->get('/collection-assignments', 'MunicipalOfficerController@collectionAssignments');
        $router->post('/collection-assignments/{id}', 'MunicipalOfficerController@changeAssignment');
        // Backward-compatible alias for older bookmarks during the transition.
        $router->get('/routes', 'MunicipalOfficerController@collectionAssignments');
        $router->get('/collection-records', 'MunicipalOfficerController@collectionRecords');
        $router->post('/collection-records/{id}/review', 'MunicipalOfficerController@reviewCollection');
        $router->get('/e-lots', 'MunicipalOfficerController@eLots');
        $router->post('/e-lots/{id}/manage', 'MunicipalOfficerController@manageELot');
        $router->get('/feedback', 'MunicipalOfficerController@feedback');
        $router->post('/feedback/{id}/review', 'MunicipalOfficerController@reviewFeedback');
        $router->get('/reports', 'MunicipalOfficerController@reports');
    });

    $router->group('/recycler', static function (Router $router): void {
        $router->get('/eligible-e-lots', 'RecyclerController@eligibleELots');
        $router->get('/e-lot/{id}', 'RecyclerController@eLotDetails');
        $router->get('/my-bids', 'RecyclerController@myBids');
        $router->post('/e-lot/{id}/bid', 'RecyclerController@placeBid');
        $router->post('/bid/{id}/update', 'RecyclerController@updateBid');
        $router->post('/bid/{id}/withdraw', 'RecyclerController@withdrawBid');
        $router->get('/awarded-e-lots', 'RecyclerController@awardedELots');
        $router->get('/awarded-e-lot/{id}', 'RecyclerController@awardedELotDetails');
        $router->get('/profile', 'RecyclerController@profile');
        $router->post('/profile/contact', 'RecyclerController@saveContact');
        $router->post('/profile/phone/request', 'RecyclerController@requestPhone');
        $router->post('/profile/phone/verify', 'RecyclerController@verifyPhone');
        $router->post('/profile/phone/resend', 'RecyclerController@resendPhone');
        $router->post('/profile/phone/cancel', 'RecyclerController@cancelPhone');
        $router->post('/profile/capability-change', 'RecyclerController@submitCapabilityChange');
        $router->post('/profile/licence-update', 'RecyclerController@submitLicenseUpdate');
        $router->get('/profile/licence-update/{requestId}/document', 'RecyclerController@licenseUpdateDocument');
        $router->get('/profile/licence-update/{requestId}/previous-document', 'RecyclerController@licensePreviousDocument');
        $router->get('/profile/licence-document', 'RecyclerController@profileLicenseDocument');
        $router->get('/reports', 'RecyclerController@reports');
    });

    $router->group('/user', static function (Router $router): void {
        $router->get('/my-requests', 'PublicUserController@myRequests');
        $router->post('/my-requests/{id}/update', 'PublicUserController@updateRequest');
        $router->post('/my-requests/{id}/delete', 'PublicUserController@deleteRequest');
        $router->get('/new-request', 'PublicUserController@newRequest');
        $router->post('/new-request', 'PublicUserController@storeRequest');
        $router->get('/feedback', 'PublicUserController@feedback');
        $router->post('/feedback', 'PublicUserController@storeFeedback');
        $router->get('/profile', 'PublicUserController@profile');
        $router->post('/profile/password', 'PublicUserController@changePassword');
        $router->post('/profile/delete', 'PublicUserController@deleteAccount');
    });

    $router->group('/collector', static function (Router $router): void {
        $router->get('/schedules', 'CollectorController@schedules');
        $router->get('/schedules/{id}', 'CollectorController@showSchedule');
        $router->get('/my-requests', 'CollectorController@myRequests');
        $router->get('/requests/{id}', 'CollectorController@showRequest');
        $router->get('/my-requests/{id}', 'CollectorController@legacyRequest');
        $router->post('/collection-records', 'CollectorController@storeRecord');
        $router->get('/collection-records/{id}', 'CollectorController@showRecord');
        $router->post('/collection-records/{id}/update', 'CollectorController@updateRecord');
        $router->post('/collection-records/{id}/delete', 'CollectorController@deleteRecord');
        $router->post('/schedules/{id}/submit', 'CollectorController@submitSchedule');
        $router->get('/initial-request', 'CollectorController@initialRequest');
                $router->get('/e-lots', 'CollectorController@eLots');
        $router->get('/e-lots/available-items', 'CollectorController@availableELotItems');
        $router->get('/e-lots/{id}', 'CollectorController@showELot');
        $router->post('/e-lots', 'CollectorController@storeELot');
        $router->post('/e-lots/{id}/update', 'CollectorController@updateELot');
        $router->post('/e-lots/{id}/delete', 'CollectorController@deleteELot');
        $router->post('/e-lots/{id}/submit', 'CollectorController@submitELot');
    });

    $router->group('/admin', static function (Router $router): void {
        $router->get('/users', 'AdminController@Users');
        $router->get('/staff/{id}', 'AdminStaffController@show');
        $router->post('/staff/{id}', 'AdminStaffController@submit');
        $router->post('/staff-requests/{id}/review', 'AdminController@reviewStaffRequest');
        $router->post('/staff-requests/{id}/provision', 'AdminController@provisionStaffRequest');
        $router->get('/staff-requests/{id}/provision-readiness', 'AdminController@staffProvisionReadiness');
        $router->get('/staff-requests/{id}/activation-management', 'AdminStaffActivationController@show');
        $router->post('/staff-requests/{id}/activation-management', 'AdminStaffActivationController@submit');
        $router->get('/recycler-verification', 'AdminController@recyclerVerification');
        $router->get('/recycler-verification/{id}', 'AdminController@recyclerDetails');
        $router->post('/recycler-verification/{id}/review', 'AdminController@reviewRecycler');
        $router->get('/categories-items', 'AdminCatalogueController@index');
        $router->post('/categories-items/items', 'AdminCatalogueController@createItem');
        $router->post('/categories-items/items/{id}', 'AdminCatalogueController@updateItem');
        $router->get('/risk-rules', 'AdminController@riskRules');
        $router->get('/reports', 'AdminController@reports');
        $router->get('/recycler-verification/{id}/license-document', 'AdminController@viewRecyclerLicense');
        $router->post('/recycler-verification/{id}/capability-changes/{requestId}/review', 'AdminController@reviewCapabilityChange');
        $router->post('/recycler-verification/{id}/document-scope', 'AdminController@proposeDocumentScope');
        $router->post('/recycler-verification/{id}/capability-scope/{scopeId}/review', 'AdminController@reviewCapabilityScope');
        $router->post('/recycler-verification/{id}/license-updates/{requestId}/review', 'AdminController@reviewLicenseUpdate');
        $router->get('/recycler-verification/{id}/license-updates/{requestId}/document', 'AdminController@viewLicenseUpdateDocument');
        $router->get('/recycler-verification/{id}/license-updates/{requestId}/previous-document', 'AdminController@viewLicensePreviousDocument');
        $router->post('/recycler-verification/{id}/renewal-scope', 'AdminController@proposeRenewalScope');
        $router->post('/recycler-verification/{id}/renewal-scope/{scopeId}/review', 'AdminController@reviewRenewalScope');
        $router->post('/recycler-verification/{id}/license-review', 'AdminController@reviewRecyclerLicense');
        $router->post('/recycler-verification/{id}/scope', 'AdminController@proposeRecyclerScope');
        $router->post('/recycler-verification/{id}/scope/{scopeId}/review', 'AdminController@reviewRecyclerScope');
        $router->get('/recycler-verification/{id}/scope/{scopeId}/document', 'AdminController@viewRecyclerScopeDocument');
        $router->post('/recycler-verification/{id}/capability-review', 'AdminController@reviewRecyclerCapability');
        $router->post('/recycler-verification/{id}/activity-review', 'AdminController@reviewRecyclerAuthorizedActivity');
        $router->post('/risk-rules/{id}/{condition}', 'AdminRiskRuleController@save');
    });
};
