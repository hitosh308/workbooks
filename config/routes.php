<?php
/**
 * Routes configuration.
 *
 * In this file, you set up routes to your controllers and their actions.
 * Routes are very important mechanism that allows you to freely connect
 * different URLs to chosen controllers and their actions (functions).
 *
 * It's loaded within the context of `Application::routes()` method which
 * receives a `RouteBuilder` instance `$routes` as method argument.
 *
 * CakePHP(tm) : Rapid Development Framework (https://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright     Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 * @link          https://cakephp.org CakePHP(tm) Project
 * @license       https://opensource.org/licenses/mit-license.php MIT License
 */

use App\Controller\Dev\UiPreviewController;
use App\Poc\GoogleOidc;
use App\Poc03\Sandbox;
use App\Service\Release\ReleaseMode;
use Cake\Routing\Route\DashedRoute;
use Cake\Routing\RouteBuilder;

use function Cake\Core\env;

/*
 * This file is loaded in the context of the `Application` class.
 * So you can use `$this` to reference the application class instance
 * if required.
 */
return function (RouteBuilder $routes): void {
    /*
     * The default class to use for all routes
     *
     * The following route classes are supplied with CakePHP and are appropriate
     * to set as the default:
     *
     * - Route
     * - InflectedRoute
     * - DashedRoute
     *
     * If no call is made to `Router::defaultRouteClass()`, the class used is
     * `Route` (`Cake\Routing\Route\Route`)
     *
     * Note that `Route` does not do any inflections on URLs which will result in
     * inconsistently cased URLs when used with `{plugin}`, `{controller}` and
     * `{action}` markers.
     */
    $routes->setRouteClass(DashedRoute::class);

    $guest = ReleaseMode::guest();
    $production = env('APP_ENV') === 'production';
    if (!$guest && !$production && GoogleOidc::enabled()) {
        $routes->prefix('Poc', function (RouteBuilder $builder): void {
            $builder->get('/google-oidc', 'GoogleOidc::index', 'poc-google-oidc');
            $builder->post('/google-oidc/start', 'GoogleOidc::start', 'poc-google-oidc-start');
            $builder->get('/google-oidc/callback', 'GoogleOidc::callback');
        });
    }

    if (!$guest && !$production && Sandbox::enabled()) {
        $routes->prefix('Poc03', function (RouteBuilder $builder): void {
            $builder->connect('/transfer', 'Transfer::index');
        });
    }

    if (!$guest) {
        $routes->prefix('Poc02', function (RouteBuilder $builder): void {
            $builder->connect('/sessions', 'Sessions::index', ['_name' => 'poc02-sessions']);
        });
    }

    if (!$guest && UiPreviewController::enabled()) {
        $routes->connect('/_dev/questions/{example}', [
            'prefix' => 'Dev',
            'controller' => 'QuestionPreview',
            'action' => 'index',
        ], [
            '_name' => 'question-preview',
            'example' => 'single|fixed|multiple|true-false|save-failure|unsubmitted',
            'pass' => ['example'],
        ]);
        $routes->connect('/_dev/ui/{screen}', [
            'prefix' => 'Dev',
            'controller' => 'UiPreview',
            'action' => 'index',
        ], [
            '_name' => 'ui-preview',
            'screen' => 'components|standard|exercise|admin|[0-9]{3}',
            'pass' => ['screen'],
        ]);
    }

    // Only routes in this scope are classified for the guest release.
    $routes->scope('/', $guest ? ['guestRelease' => true] : [], function (RouteBuilder $builder) use ($guest): void {
        /*
         * Here, we are connecting '/' (base path) to a controller called 'Pages',
         * its action called 'display', and we pass a param to select the view file
         * to use (in this case, templates/Pages/home.php)...
         */
        $builder->get('/', 'Catalog::home');
        foreach (\App\Controller\InformationController::PAGES as $page => $title) {
            $builder->connect('/' . $page, ['controller' => 'Information', 'action' => 'show', 'page' => $page])
                ->setMethods($page === 'contact' && !$guest ? ['GET', 'HEAD', 'POST'] : ['GET', 'HEAD'])->setPass(['page']);
        }
        $builder->connect('/announcements', 'Announcements::index')->setMethods(['GET', 'HEAD']);
        $builder->connect('/announcements/{id}', 'Announcements::detail')->setMethods(['GET', 'HEAD'])
            ->setPatterns(['id' => '[1-9][0-9]{0,17}'])->setPass(['id']);

        $builder->get('/analytics/frame', 'AnalyticsConsent::frame');
        $builder->get('/robots.txt', 'Catalog::robots');
        $builder->get('/sitemap.xml', 'Catalog::sitemap');
        $builder->get('/materials/{exam}/{material}/image', 'Catalog::materialImage')
            ->setPatterns(['exam' => '[1-9][0-9]*', 'material' => '[1-9][0-9]*'])->setPass(['exam', 'material']);
        $builder->get('/certifications', 'Catalog::index');
        $builder->get('/certifications/search', 'Catalog::search');
        $builder->get('/categories/{code}', 'Catalog::category')->setPass(['code']);
        $builder->get('/certifications/{code}', 'Catalog::detail')
            ->setPatterns(['code' => '(?!search(?:/|$))[^/]+'])->setPass(['code']);
        $builder->get('/certifications/{code}/{version}', 'Catalog::version')->setPass(['code', 'version']);

        $builder->get('/admin', 'AdminOperations::dashboard');
        $builder->get('/admin/login', 'AdminAuth::login');
        $builder->post('/admin/login', 'AdminAuth::signIn');
        $builder->post('/admin/logout', 'AdminAuth::logout');
        $builder->post('/admin/password/change', 'AdminAuth::change');
        $builder->get('/admin/announcements', 'AdminAnnouncements::index');
        $builder->get('/admin/announcements/new', 'AdminAnnouncements::edit');
        $builder->get('/admin/announcements/{id}', 'AdminAnnouncements::edit')
            ->setPatterns(['id' => '[1-9][0-9]{0,17}'])->setPass(['id']);
        $builder->post('/admin/announcements/new/{operation}', 'AdminAnnouncements::change')
            ->setPatterns(['operation' => 'draft|publish'])->setPass(['operation']);
        $builder->post('/admin/announcements/{id}/{operation}', 'AdminAnnouncements::change')
            ->setPatterns(['id' => '[1-9][0-9]{0,17}', 'operation' => 'draft|publish|stop'])
            ->setPass(['operation', 'id']);

        $builder->get('/admin/accounts', 'AdminAuth::accounts');
        $builder->post('/admin/accounts/actions/{operation}', 'AdminAuth::manage')
            ->setPatterns(['operation' => 'add|reset|disable'])->setPass(['operation']);

        $builder->get('/admin/quality', ['controller' => 'AdminImports', 'action' => 'index', 'reviews' => true]);
        $builder->post('/admin/quality/actions/{operation}', 'AdminImports::qualityChange')
            ->setPatterns(['operation' => 'verify|resolve|accept-warn|approve|publish|draft|archive|republish|stop-group|stop-shared-material|stop-shared-image'])->setPass(['operation']);
        $builder->post('/admin/quality/aut/{operation}', 'AdminImports::autQualityChange')
            ->setPatterns(['operation' => 'publish|republish|archive'])->setPass(['operation']);
        foreach (['/admin/quality', '/admin/api/v1/reviews'] as $base) {
            $builder->post($base . '/validate', ['controller' => 'AdminImports', 'action' => 'validatePackage', 'reviews' => true]);
            $builder->post($base . '/{id}/commit', ['controller' => 'AdminImports', 'action' => 'commit', 'reviews' => true])->setPass(['id']);
            $builder->get($base . '/{id}', ['controller' => 'AdminImports', 'action' => 'result', 'reviews' => true])->setPass(['id']);
        }

        $builder->get('/admin/aut-production', 'AdminAutProduction::index');
        $builder->post('/admin/aut-production', 'AdminAutProduction::issue');
        $builder->post('/admin/aut-production/{operation}', 'AdminAutProduction::change')
            ->setPatterns(['operation' => 'reserve|change|cancel|retry|stop|resume|disable|enable|limit|skill|hold|release|close'])
            ->setPass(['operation']);

        $builder->get('/admin/imports', 'AdminImports::index');
        $builder->get('/admin/imports/export', 'AdminImports::export');
        foreach (['/admin/imports', '/admin/api/v1/imports'] as $base) {
            $builder->post($base . '/validate', 'AdminImports::validatePackage');
            $builder->post($base . '/{id}/commit', 'AdminImports::commit')->setPass(['id']);
            $builder->get($base . '/{id}', 'AdminImports::result')->setPass(['id']);
        }

        $builder->get('/admin/questions/groups/{id}', 'AdminContent::group')
            ->setPatterns(['id' => '[1-9][0-9]{0,17}'])->setPass(['id']);
        $builder->get('/admin/questions/media/{version}/{code}', 'AdminContent::media')
            ->setPatterns(['version' => '[1-9][0-9]*', 'code' => '[A-Za-z0-9_-]{1,64}'])->setPass(['version', 'code']);
        $builder->connect('/admin/catalog/integrated-imports', 'AdminCatalogImport::index')
            ->setMethods(['GET', 'HEAD', 'POST']);
        $builder->get('/admin/catalog/integrated-imports/examples/{kind}', 'AdminCatalogImport::example')
            ->setPatterns(['kind' => '(?:create|patch)(?:-v2)?'])->setPass(['kind']);
        $builder->connect('/admin/catalog/imports', 'AdminPresentation::imports')->setMethods(['GET', 'HEAD', 'POST']);
        $builder->get('/admin/catalog/drafts', 'AdminPresentation::drafts');
        $builder->connect('/admin/catalog/drafts/batches/{batch}/approval', 'AdminPresentation::receiptApproval')
            ->setMethods(['GET', 'HEAD', 'POST'])->setPatterns(['batch' => '[1-9][0-9]*'])->setPass(['batch']);
        $builder->connect('/admin/catalog/drafts/{item}', 'AdminPresentation::draft')
            ->setMethods(['GET', 'HEAD', 'POST'])->setPatterns(['item' => '[1-9][0-9]*'])->setPass(['item']);
        $builder->connect('/admin/catalog/{cert}/{exam}/{kind}', 'AdminPresentation::manage')
            ->setMethods(['GET', 'HEAD', 'POST'])
            ->setPatterns(['cert' => '[1-9][0-9]*', 'exam' => '[0-9]+', 'kind' => 'profile|metrics|schedule|materials|images'])
            ->setPass(['cert', 'exam', 'kind']);
        $builder->get('/admin/catalog/images/{code}', 'AdminPresentation::image')
            ->setPatterns(['code' => '[A-Za-z0-9_-]{1,64}'])->setPass(['code']);
        $builder->get('/admin/categories', 'AdminCategories::index');
        $builder->connect('/admin/categories/{operation}', 'AdminCategories::manage')
            ->setMethods(['GET', 'HEAD', 'POST'])->setPatterns(['operation' => 'create'])->setPass(['operation']);
        $builder->connect('/admin/categories/{operation}/{id}', 'AdminCategories::manage')
            ->setMethods(['GET', 'HEAD', 'POST'])
            ->setPatterns(['operation' => 'edit|delete', 'id' => '[1-9][0-9]{0,17}'])->setPass(['operation', 'id']);
        $builder->connect('/admin/certifications/create', 'AdminContent::manageCertification')
            ->setMethods(['GET', 'HEAD', 'POST']);
        $builder->connect('/admin/certifications/edit/{id}', 'AdminContent::manageCertification')
            ->setMethods(['GET', 'HEAD', 'POST'])->setPatterns(['id' => '[1-9][0-9]*'])->setPass(['id']);
        $builder->connect('/admin/sources/{id}/public-link', 'AdminContent::sourcePublicLink')
            ->setMethods(['GET', 'HEAD', 'POST'])->setPatterns(['id' => '[1-9][0-9]*'])->setPass(['id']);
        $sections = 'certifications|exam-versions|questions';
        $builder->get('/admin/{section}', 'AdminContent::index')
            ->setPatterns(['section' => $sections])->setPass(['section']);
        foreach (\App\Service\Admin\ContentChanges::ACTIONS as $section => $actions) {
            $builder->post('/admin/' . $section . '/actions/{operation}', ['controller' => 'AdminContent',
                'action' => 'change', 'section' => $section])
                ->setPatterns(['operation' => implode('|', array_keys($actions))])->setPass(['section', 'operation']);
        }

        $builder->get('/mypage', 'Practice::mypage');
        $builder->get('/review', 'Practice::review');
        $builder->get('/review/bookmarks', [
            'controller' => 'Practice', 'action' => 'review', 'bookmarkList' => true,
        ]);
        $builder->get('/mock-test/setup', ['controller' => 'Practice', 'action' => 'setup', 'mockScreen' => true]);
        $builder->get('/mock-test/{id}', 'Practice::show')->setPass(['id']);
        $builder->get('/mock-test/{id}/explanation/{position}', 'Practice::explanation')->setPass(['id', 'position']);
        $builder->get('/mock-test/{id}/result', 'Practice::result')->setPass(['id']);
        $builder->get('/practice/setup', 'Practice::setup');
        $builder->get('/practice/{id}', 'Practice::show')->setPass(['id']);
        $builder->get('/practice/{id}/explanation/{position}', 'Practice::explanation')->setPass(['id', 'position']);
        $builder->get('/practice/{id}/media/{position}/{code}', 'Practice::media')
            ->setPass(['id', 'position', 'code']);
        $builder->get('/practice/{id}/result', 'Practice::result')->setPass(['id']);
        foreach (['practice' => false, 'mock-test' => true] as $prefix => $mock) {
            $builder->connect('/' . $prefix . '/{id}/result/materials/{material}/image', [
                'controller' => 'Practice', 'action' => 'resultMaterialImage', 'mockScreen' => $mock,
            ])->setMethods(['GET', 'HEAD'])->setPatterns(['material' => '[1-9][0-9]*'])->setPass(['id', 'material']);
        }
        $builder->get('/questions/{code}', 'Practice::individual')->setPass(['code']);
        $builder->get('/questions/{code}/media/{media}', 'Practice::individualMedia')->setPass(['code', 'media']);
        $builder->post('/learning', 'Practice::start');
        $builder->post('/learning/{id}/{operation}', 'Practice::action')
            ->setPatterns(['operation' => 'answer|pause|resume|terminate|navigate|draft|submit'])->setPass(['id', 'operation']);
        $builder->post('/learning-bookmarks/{code}', 'Practice::bookmark')->setPass(['code']);
        $builder->post('/learning-preferences/{exam}', 'Practice::saveSettings')->setPass(['exam']);
        $builder->scope('/api/v1', function (RouteBuilder $api): void {
            $api->put('/analytics-consent', 'AnalyticsConsent::update');
            $api->post('/operation-contexts', 'Practice::issueOperation');
            $api->get('/review/summary', [
                'controller' => 'Practice', 'action' => 'api', 'apiOperation' => 'reviewSummary',
            ]);
            $api->post('/learning-sessions', ['controller' => 'Practice', 'action' => 'api', 'apiOperation' => 'start']);
            $api->get('/learning-sessions/{id}', ['controller' => 'Practice', 'action' => 'api', 'apiOperation' => 'state'])
                ->setPass(['id']);
            $api->get('/learning-sessions/{id}/items/{position}', [
                'controller' => 'Practice', 'action' => 'api', 'apiOperation' => 'item',
            ])->setPass(['id', 'position']);
            $api->get('/learning-sessions/{id}/result', ['controller' => 'Practice', 'action' => 'api', 'apiOperation' => 'result'])
                ->setPass(['id']);
            $api->put('/learning-sessions/{id}/drafts/{position}', [
                'controller' => 'Practice', 'action' => 'api', 'apiOperation' => 'draft',
            ])->setPass(['id', 'position']);
            $api->post('/learning-sessions/{id}/submit', [
                'controller' => 'Practice', 'action' => 'api', 'apiOperation' => 'submit',
            ])->setPass(['id']);
            foreach (['answers' => 'answer', 'pause' => 'pause', 'resume' => 'resume', 'terminate' => 'terminate']
                as $path => $action
            ) {
                $api->post('/learning-sessions/{id}/' . $path, [
                    'controller' => 'Practice', 'action' => 'api', 'apiOperation' => $action,
                ])->setPass(['id']);
            }
            $api->put('/bookmarks/{id}', ['controller' => 'Practice', 'action' => 'api', 'apiOperation' => 'register'])->setPass(['id']);
            $api->delete('/bookmarks/{id}', ['controller' => 'Practice', 'action' => 'api', 'apiOperation' => 'remove'])->setPass(['id']);
            $api->put('/learning-preferences/{id}', [
                'controller' => 'Practice', 'action' => 'api', 'apiOperation' => 'preferences',
            ])->setPass(['id']);
        });

    });

    if (!$guest) {
        $routes->scope('/', function (RouteBuilder $builder): void {
            foreach (['members', 'question-reports'] as $section) {
                $route = ['controller' => 'AdminOperations', 'section' => $section];
                $builder->get('/admin/' . $section, $route + ['action' => 'index'])->setPass(['section']);
                if ($section === 'members') {
                    $builder->post('/admin/members/search', $route + ['action' => 'index'])->setPass(['section']);
                }
                $builder->post('/admin/' . $section . '/{id}', $route + ['action' => 'change'])
                    ->setPatterns(['id' => '[1-9][0-9]*'])->setPass(['section', 'id']);
            }

            $builder->get('/account/login', 'MemberAccess::index');
            $builder->post('/account/login/start', 'MemberAccess::start');
            $builder->get('/account/login/callback', 'MemberAccess::callback');
            $builder->post('/account/login/consent', 'MemberAccess::consent');
            $builder->get('/account/login/policy/{id}/{hash}', 'MemberAccess::policy')
                ->setPatterns(['id' => '[1-9][0-9]*', 'hash' => '[0-9a-f]{64}'])->setPass(['id', 'hash']);
            $builder->post('/account/logout', 'MemberAccess::logout');
            $builder->get('/account/history-migration', 'HistoryMigrations::index');
            $builder->post('/account/history-migration', 'HistoryMigrations::confirm');
            $builder->get('/account/history-migration/{id}', 'HistoryMigrations::completed')->setPass(['id']);
            $builder->get('/account/settings', 'MemberAccess::settings');
            $builder->get('/account/withdrawal', 'MemberAccess::withdrawal');
            $builder->post('/account/withdrawal/reauth', 'MemberAccess::withdrawalReauth');
            $builder->post('/account/withdrawal/confirm', 'MemberAccess::withdrawalConfirm');

            foreach (['question-reports', 'certification-requests'] as $kind) {
                $route = ['controller' => 'Operations', 'action' => 'submission', 'kind' => $kind];
                $builder->connect('/' . $kind . '/new', $route)->setMethods(['GET', 'POST'])->setPass(['kind']);
                $builder->post('/api/v1/' . $kind, $route)->setPass(['kind']);
            }
            $builder->get('/mypage/history', 'Practice::history');
            $builder->get('/mypage/history/{id}/media/{position}/{code}', 'Practice::historyMedia')
                ->setPass(['id', 'position', 'code']);
            $builder->get('/mypage/statistics/{certification}/{version}', 'Practice::statistics')
                ->setPass(['certification', 'version']);
            $builder->scope('/api/v1', function (RouteBuilder $api): void {
                $api->get('/history-migrations/preview', 'HistoryMigrations::preview');
                $api->post('/history-migrations', 'HistoryMigrations::execute');
                $api->get('/history-migrations/{id}', 'HistoryMigrations::result')->setPass(['id']);
            });
            $builder->connect('/pages/*', 'Pages::display');
        });
    }

    /*
     * If you need a different set of middleware or none at all,
     * open new scope and define routes there.
     *
     * ```
     * $routes->scope('/api', function (RouteBuilder $builder): void {
     *     // No $builder->applyMiddleware() here.
     *
     *     // Parse specified extensions from URLs
     *     // $builder->setExtensions(['json', 'xml']);
     *
     *     // Connect API actions here.
     * });
     * ```
     */
};
