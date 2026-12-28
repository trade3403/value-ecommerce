<?php
declare(strict_types=1);
use think\facade\Route;
Route::get('api/v1/health', function () {
    return json(['data' => ['status' => 'ok', 'service' => 'value-ecommerce-api']]);
});
require_once dirname(__DIR__) . '/app/AuthApi.php';
Route::post('api/v1/auth/login', function (\think\Request $request) { return \app\AuthApi::login($request); });
Route::post('api/v1/auth/logout', function (\think\Request $request) { return \app\AuthApi::logout($request); });
Route::get('api/v1/auth/me', function (\think\Request $request) { return \app\AuthApi::read($request,'me'); });
Route::get('api/v1/admin/users', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-users'); });
Route::get('api/v1/admin/merchants', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-merchants'); });
Route::get('api/v1/admin/users/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-users',true); });
Route::get('api/v1/admin/merchants/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-merchants',true); });
require_once dirname(__DIR__) . '/app/MerchantOnboardingOps.php';
Route::get('api/v1/admin/merchant-onboarding-requests/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-merchant-onboarding-requests',true); });
Route::get('api/v1/admin/merchant-onboarding-requests', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-merchant-onboarding-requests'); });
Route::post('api/v1/admin/merchant-onboarding-requests/review', function (\think\Request $request) { return \app\AuthApi::reviewMerchantOnboarding($request); });
Route::get('api/v1/merchant/onboarding-requests/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-onboarding-requests',true); });
Route::get('api/v1/merchant/onboarding-requests', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-onboarding-requests'); });
Route::post('api/v1/merchant/onboarding-requests/submit', function (\think\Request $request) { return \app\AuthApi::submitMerchantOnboarding($request); });
Route::get('api/v1/admin/stores', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-stores'); });
Route::get('api/v1/admin/stores/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-stores',true); });
Route::get('api/v1/admin/products', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-products'); });
Route::get('api/v1/admin/products/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-products',true); });
Route::get('api/v1/admin/products/status', function (\think\Request $request) { return \app\AuthApi::inspectCatalogProductStatus($request); });
Route::post('api/v1/admin/products/status', function (\think\Request $request) { return \app\AuthApi::transitionCatalogProductStatus($request); });
Route::get('api/v1/merchant/stores', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-stores'); });
Route::get('api/v1/merchant/shop-profile', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-stores',true); });

Route::get('api/v1/merchant/products', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-products'); });
Route::get('api/v1/admin/orders', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-orders'); });
Route::get('api/v1/merchant/orders', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-orders'); });
Route::get('api/v1/admin/orders/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-orders',true); });
Route::get('api/v1/merchant/orders/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-orders',true); });
Route::get('api/v1/admin/inventory', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-inventory'); });
Route::get('api/v1/merchant/inventory', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-inventory'); });
Route::get('api/v1/admin/contribution-accounts/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-contribution-accounts',true); });
Route::get('api/v1/admin/contribution-accounts', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-contribution-accounts'); });
Route::get('api/v1/admin/contribution-entries', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-contribution-entries'); });
Route::get('api/v1/admin/voucher-accounts/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-voucher-accounts',true); });
Route::get('api/v1/admin/voucher-accounts', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-voucher-accounts'); });
Route::get('api/v1/admin/voucher-intents', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-voucher-intents'); });
Route::get('api/v1/admin/voucher-batches', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-voucher-batches'); });
Route::get('api/v1/merchant/contribution-accounts/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-contribution-accounts',true); });
Route::get('api/v1/merchant/contribution-accounts', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-contribution-accounts'); });
Route::get('api/v1/merchant/contribution-entries', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-contribution-entries'); });
Route::get('api/v1/merchant/voucher-accounts/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-voucher-accounts',true); });
Route::get('api/v1/merchant/voucher-accounts', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-voucher-accounts'); });
Route::get('api/v1/merchant/voucher-intents', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-voucher-intents'); });
require_once dirname(__DIR__) . '/app/ProviderOps.php';
Route::get('api/v1/admin/providers/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-providers',true); });
Route::get('api/v1/admin/providers', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-providers'); });
Route::post('api/v1/admin/providers/status', function (\think\Request $request) { return \app\AuthApi::setProviderStatus($request); });
Route::get('api/v1/admin/regions', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-regions'); });
Route::get('api/v1/admin/teams', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-teams'); });
Route::get('api/v1/admin/rank-definitions', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-rank-definitions'); });
Route::get('api/v1/admin/rank-reviews', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-rank-reviews'); });
Route::get('api/v1/merchant/concession-drafts', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-concession-drafts'); });
Route::get('api/v1/admin/concession-rates', function (\think\Request $request) { return \app\AuthApi::engagementConfigRead($request,'admin-concession'); });
Route::post('api/v1/admin/concession-rates/save', function (\think\Request $request) { return \app\AuthApi::engagementConfigSave($request,'admin-concession'); });
Route::get('api/v1/merchant/concession-rate', function (\think\Request $request) { return \app\AuthApi::engagementConfigRead($request,'merchant-concession'); });
Route::post('api/v1/merchant/concession-rate/save', function (\think\Request $request) { return \app\AuthApi::engagementConfigSave($request,'merchant-concession'); });

Route::get('api/v1/admin/daily-signin', function (\think\Request $request) {
    return \app\AuthApi::dailySigninAdmin($request,'config');
});
Route::post('api/v1/admin/daily-signin/save', function (\think\Request $request) {
    return \app\AuthApi::dailySigninAdmin($request,'save');
});
Route::get('api/v1/admin/daily-signin/records', function (\think\Request $request) {
    return \app\AuthApi::dailySigninAdmin($request,'records');
});

Route::get('api/v1/admin/task-rewards', function (\think\Request $request) { return \app\AuthApi::engagementConfigRead($request,'admin-tasks'); });
Route::post('api/v1/admin/task-rewards/save', function (\think\Request $request) { return \app\AuthApi::engagementConfigSave($request,'admin-tasks'); });
Route::get('api/v1/admin/reward-video-rule', function (\think\Request $request) { return \app\AuthApi::engagementConfigRead($request,'admin-reward-video'); });
Route::post('api/v1/admin/reward-video-rule/save', function (\think\Request $request) { return \app\AuthApi::engagementConfigSave($request,'admin-reward-video'); });

Route::get('api/v1/admin/reward-campaign-policy', function (\think\Request $request) { return \app\AuthApi::rewardCampaignPolicyAction($request,'read'); });
Route::post('api/v1/admin/reward-campaign-policy/save', function (\think\Request $request) { return \app\AuthApi::rewardCampaignPolicyAction($request,'save'); });
require_once dirname(__DIR__) . '/app/GiftAdminController.php';
Route::get('api/v1/admin/gift-packages', function (\think\Request $request) { return \app\AuthApi::engagementConfigRead($request,'admin-gifts'); });
Route::post('api/v1/admin/gift-packages/save', function (\think\Request $request) { return \app\AuthApi::engagementConfigSave($request,'admin-gifts'); });
Route::post('api/v1/admin/gift-packages/images/upload', function (\think\Request $request) { return \app\GiftAdminController::upload($request); });
Route::get('api/v1/admin/gift-packages/images/content', function (\think\Request $request) { return \app\GiftAdminController::image($request); });
require_once dirname(__DIR__) . '/app/GiftZoneAdminController.php';
Route::get('api/v1/admin/gift-zone/products', function (\think\Request $request) { return \app\GiftZoneAdminController::list($request); });
Route::get('api/v1/admin/gift-zone/products/detail', function (\think\Request $request) { return \app\GiftZoneAdminController::detail($request); });
Route::get('api/v1/admin/gift-zone/catalog', function (\think\Request $request) { return \app\GiftZoneAdminController::catalog($request); });
Route::post('api/v1/admin/gift-zone/products/save', function (\think\Request $request) { return \app\GiftZoneAdminController::save($request); });
Route::get('api/v1/admin/gift-zone/reward', function (\think\Request $request) { return \app\GiftZoneAdminController::rewardRead($request); });
Route::post('api/v1/admin/gift-zone/reward/save', function (\think\Request $request) { return \app\GiftZoneAdminController::rewardSave($request); });
Route::get('api/v1/admin/member-gift/config', function (\think\Request $request) { return \app\GiftZoneAdminController::memberConfigRead($request); });
Route::post('api/v1/admin/member-gift/config/save', function (\think\Request $request) { return \app\GiftZoneAdminController::memberConfigSave($request); });
Route::get('api/v1/admin/identity-verifications', function (\think\Request $request) { return \app\GiftZoneAdminController::identityList($request); });
Route::post('api/v1/admin/identity-verifications/review', function (\think\Request $request) { return \app\GiftZoneAdminController::identityReview($request); });
Route::get('api/v1/admin/payment-channel', function (\think\Request $request) { return \app\AuthApi::paymentChannelRead($request); });
Route::post('api/v1/admin/payment-channel/save', function (\think\Request $request) { return \app\AuthApi::paymentChannelSave($request); });
Route::get('api/v1/admin/settlement-config', function (\think\Request $request) { return \app\AuthApi::settlementConfigRead($request); });
Route::post('api/v1/admin/settlement-config/save', function (\think\Request $request) { return \app\AuthApi::settlementConfigSave($request); });
Route::get('api/v1/admin/settlement-statements', function (\think\Request $request) { return \app\AuthApi::settlementStatementsList($request); });
Route::get('api/v1/admin/settlement-statements/detail', function (\think\Request $request) { return \app\AuthApi::settlementStatementDetail($request); });
Route::post('api/v1/admin/settlement-statements/generate', function (\think\Request $request) { return \app\AuthApi::settlementGenerate($request); });
Route::post('api/v1/admin/settlement-statements/confirm', function (\think\Request $request) { return \app\AuthApi::settlementConfirm($request); });
Route::get('api/v1/admin/local-life-config', function (\think\Request $request) { return \app\AuthApi::localLifeConfigRead($request); });
Route::post('api/v1/admin/local-life-config/save', function (\think\Request $request) { return \app\AuthApi::localLifeConfigSave($request); });
Route::get('api/v1/admin/local-life-intents', function (\think\Request $request) { return \app\AuthApi::localLifeIntentList($request); });
Route::get('api/v1/admin/local-life-catalog', function (\think\Request $request) { return \app\AuthApi::localLifeCatalogList($request); });
Route::post('api/v1/admin/local-life-catalog/category/save', function (\think\Request $request) { return \app\AuthApi::localLifeCategorySave($request); });
Route::post('api/v1/admin/local-life-catalog/service/save', function (\think\Request $request) { return \app\AuthApi::localLifeServiceSave($request); });
Route::get('api/v1/admin/food-config', function (\think\Request $request) { return \app\AuthApi::foodConfigRead($request); });
Route::post('api/v1/admin/food-config/save', function (\think\Request $request) { return \app\AuthApi::foodConfigSave($request); });
Route::get('api/v1/admin/food-intents', function (\think\Request $request) { return \app\AuthApi::foodIntentList($request); });
Route::get('api/v1/admin/food-catalog', function (\think\Request $request) { return \app\AuthApi::foodCatalogList($request); });
Route::post('api/v1/admin/food-catalog/brand/save', function (\think\Request $request) { return \app\AuthApi::foodBrandSave($request); });
Route::post('api/v1/admin/food-catalog/menu/save', function (\think\Request $request) { return \app\AuthApi::foodMenuSave($request); });
Route::post('api/v1/admin/settlement-statements/mark-paid', function (\think\Request $request) { return \app\AuthApi::settlementMarkPaid($request); });
Route::post('api/v1/admin/merchant-payout-accounts/save', function (\think\Request $request) { return \app\AuthApi::merchantPayoutAccountSave($request); });
Route::get('api/v1/admin/merchant-payout-accounts', function (\think\Request $request) { return \app\AuthApi::merchantPayoutAccountRead($request); });
Route::get('api/v1/admin/support-inquiries', function (\think\Request $request) { return \app\AuthApi::supportInquiriesList($request); });
Route::get('api/v1/admin/support-inquiries/detail', function (\think\Request $request) { return \app\AuthApi::supportInquiryDetail($request); });
Route::post('api/v1/admin/support-inquiries/reply', function (\think\Request $request) { return \app\AuthApi::supportInquiryReply($request); });
Route::get('api/v1/admin/legal-documents', function (\think\Request $request) { return \app\AuthApi::legalDocumentsList($request); });
Route::get('api/v1/admin/legal-documents/detail', function (\think\Request $request) { return \app\AuthApi::legalDocumentDetail($request); });
Route::post('api/v1/admin/legal-documents/save', function (\think\Request $request) { return \app\AuthApi::legalDocumentSave($request); });
require_once dirname(__DIR__) . '/app/HomeBannerAdminController.php';
Route::get('api/v1/admin/home-banners', function (\think\Request $request) { return \app\HomeBannerAdminController::listing($request); });
Route::get('api/v1/admin/home-banners/detail', function (\think\Request $request) { return \app\HomeBannerAdminController::detail($request); });
Route::post('api/v1/admin/home-banners/save', function (\think\Request $request) { return \app\HomeBannerAdminController::save($request); });
Route::post('api/v1/admin/home-banners/delete', function (\think\Request $request) { return \app\HomeBannerAdminController::delete($request); });
Route::post('api/v1/admin/home-banners/images/upload', function (\think\Request $request) { return \app\HomeBannerAdminController::upload($request); });
Route::get('api/v1/admin/home-banners/images/content', function (\think\Request $request) { return \app\HomeBannerAdminController::image($request); });
Route::get('api/v1/admin/reward-video-clips', function (\think\Request $request) { return \app\AuthApi::rewardVideoClipsList($request); });
Route::post('api/v1/admin/reward-video-clips/upload', function (\think\Request $request) { return \app\AuthApi::rewardVideoClipsUpload($request); });
Route::post('api/v1/admin/reward-video-clips/publish', function (\think\Request $request) { return \app\AuthApi::rewardVideoClipsPublish($request); });
Route::get('api/v1/merchant/tip-intents', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-tip-intents'); });
Route::get('api/v1/admin/tasks', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-tasks'); });
Route::get('api/v1/admin/task-submissions', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-task-submissions'); });
Route::get('api/v1/admin/ad-placements', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-ad-placements'); });
Route::get('api/v1/admin/ad-reviews', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-ad-reviews'); });
Route::get('api/v1/admin/ad-view-reports', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-ad-view-reports'); });
Route::get('api/v1/merchant/ad-content', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-ad-content'); });
Route::get('api/v1/merchant/ad-view-reports', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-ad-view-reports'); });
Route::get('api/v1/admin/video-playback/content', function (\think\Request $request) { return \app\AuthApi::previewVideo($request); });

// VE_VIDEO_CATEGORY_MANAGEMENT
Route::get('api/v1/admin/video-categories', function (\think\Request $request) {
    return \app\AuthApi::videoCategoryManagement($request,'admin-list');
});
Route::post('api/v1/admin/video-categories/save', function (\think\Request $request) {
    return \app\AuthApi::videoCategoryManagement($request,'save');
});
Route::post('api/v1/admin/video-categories/delete', function (\think\Request $request) {
    return \app\AuthApi::videoCategoryManagement($request,'delete');
});
Route::get('api/v1/admin/video-recommendation', function (\think\Request $request) {
    return \app\AuthApi::videoCategoryManagement($request,'recommendation-list');
});
Route::post('api/v1/admin/video-recommendation/save', function (\think\Request $request) {
    return \app\AuthApi::videoCategoryManagement($request,'recommend');
});
Route::get('api/v1/merchant/video-categories', function (\think\Request $request) {
    return \app\AuthApi::videoCategoryManagement($request,'merchant-list');
});

Route::get('api/v1/admin/video-content', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-video-content'); });
Route::get('api/v1/admin/video-versions', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-video-versions'); });
Route::get('api/v1/admin/video-products', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-video-products'); });
Route::get('api/v1/admin/video-reviews', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-video-reviews'); });
require_once dirname(__DIR__) . '/app/ProductReviewAdminController.php';
Route::get('api/v1/admin/product-reviews', function (\think\Request $request) { return \app\ProductReviewAdminController::listing($request); });
Route::get('api/v1/admin/product-reviews/detail', function (\think\Request $request) { return \app\ProductReviewAdminController::detail($request); });
Route::post('api/v1/admin/product-reviews/decide', function (\think\Request $request) { return \app\ProductReviewAdminController::decide($request); });
Route::get('api/v1/admin/video-lifecycle', function (\think\Request $request) { return \app\AuthApi::videoLifecycleRead($request, 'admin'); });
Route::get('api/v1/admin/video-review-preview', function (\think\Request $request) { return \app\AuthApi::videoReviewPreview($request); });
Route::get('api/v1/merchant/video-lifecycle', function (\think\Request $request) { return \app\AuthApi::videoLifecycleRead($request, 'merchant'); });

Route::get('api/v1/merchant/reward-campaign-policy', function (\think\Request $request) { return \app\AuthApi::merchantRewardCampaignAction($request,'policy'); });
Route::get('api/v1/merchant/reward-campaign', function (\think\Request $request) { return \app\AuthApi::merchantRewardCampaignAction($request,'read'); });
Route::post('api/v1/merchant/reward-campaign/save', function (\think\Request $request) { return \app\AuthApi::merchantRewardCampaignAction($request,'save'); });

Route::post('api/v1/merchant/reward-campaign-reviews/submit', function (\think\Request $request) { return \app\AuthApi::rewardCampaignReviewAction($request,'submit'); });
Route::get('api/v1/admin/reward-campaign-reviews', function (\think\Request $request) { return \app\AuthApi::rewardCampaignReviewAction($request,'list'); });
Route::post('api/v1/admin/reward-campaign-reviews/decide', function (\think\Request $request) { return \app\AuthApi::rewardCampaignReviewAction($request,'decide'); });
require_once dirname(__DIR__) . '/app/RewardCampaignOpsApi.php';
Route::get('api/v1/admin/reward-campaign-funding/accounts', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'admin','accounts'); });
Route::get('api/v1/admin/reward-campaign-funding/entries', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'admin','entries'); });
Route::get('api/v1/admin/reward-campaign-funding/credits', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'admin','credits'); });
Route::get('api/v1/admin/reward-campaign-funding/holds', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'admin','holds'); });
Route::post('api/v1/admin/reward-campaign-funding/credit-apply', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'admin','credit-apply'); });
Route::post('api/v1/admin/reward-campaign-funding/credit-decide', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'admin','credit-decide'); });
Route::post('api/v1/admin/reward-campaign-funding/credit-post', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'admin','credit-post'); });
Route::get('api/v1/admin/reward-campaign-funding/reconcile', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'admin','reconcile'); });
Route::get('api/v1/admin/reward-campaign-stats', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'admin','stats'); });
Route::get('api/v1/admin/reward-campaign-exceptions', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'admin','exceptions'); });
Route::post('api/v1/admin/reward-campaign-cleanup', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'admin','cleanup'); });
Route::post('api/v1/admin/reward-campaign-lifecycle', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'admin','lifecycle'); });
Route::get('api/v1/merchant/reward-campaign-funding/accounts', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'merchant','accounts'); });
Route::get('api/v1/merchant/reward-campaign-funding/entries', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'merchant','entries'); });
Route::get('api/v1/merchant/reward-campaign-funding/credits', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'merchant','credits'); });
Route::get('api/v1/merchant/reward-campaign-funding/holds', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'merchant','holds'); });
Route::post('api/v1/merchant/reward-campaign-funding/credit-apply', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'merchant','credit-apply'); });
Route::get('api/v1/merchant/reward-campaign-stats', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'merchant','stats'); });
Route::post('api/v1/merchant/reward-campaign-lifecycle', function (\think\Request $request) { return \app\RewardCampaignOpsApi::handle($request,'merchant','lifecycle'); });
Route::get('api/v1/merchant/video-statistics', function (\think\Request $request) { return \app\AuthApi::videoStatistics($request); });
Route::post('api/v1/merchant/video-drafts/create', function (\think\Request $request) { return \app\AuthApi::createVideoDraft($request); });
Route::post('api/v1/merchant/video-drafts/metadata', function (\think\Request $request) { return \app\AuthApi::saveVideoDraftMetadata($request); });

Route::get('api/v1/merchant/video-media/preview', function (\think\Request $request) {
    return \app\AuthApi::videoSavedMedia($request,'merchant','video');
});

Route::get('api/v1/merchant/video-media/cover', function (\think\Request $request) {
    return \app\AuthApi::videoSavedMedia($request,'merchant','cover');
});

Route::get('api/v1/admin/video-media/cover', function (\think\Request $request) {
    return \app\AuthApi::videoSavedMedia($request,'admin','cover');
});

Route::post('api/v1/merchant/video-assets/upload', function (\think\Request $request) { return \app\AuthApi::uploadVideoDraftAsset($request); });
Route::post('api/v1/merchant/video-reviews/submit', function (\think\Request $request) { return \app\AuthApi::videoLifecycle($request,'submit'); });
Route::post('api/v1/admin/video-reviews/decide', function (\think\Request $request) { return \app\AuthApi::videoLifecycle($request,'decide'); });
Route::post('api/v1/admin/video-publication/publish', function (\think\Request $request) { return \app\AuthApi::videoLifecycle($request,'publish'); });
Route::post('api/v1/admin/video-publication/unpublish', function (\think\Request $request) { return \app\AuthApi::videoLifecycle($request,'unpublish'); });
Route::get('api/v1/merchant/video-content', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-video-content'); });
Route::get('api/v1/merchant/video-versions', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-video-versions'); });
Route::get('api/v1/merchant/video-products', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-video-products'); });
Route::get('api/v1/merchant/video-reviews', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-video-reviews'); });
Route::get('api/v1/admin/risk-cases/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-risk-cases',true); });
Route::get('api/v1/admin/risk-cases', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-risk-cases'); });
Route::get('api/v1/admin/risk-events', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-risk-events'); });
Route::get('api/v1/admin/refund-requests/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-refund-requests',true); });
Route::get('api/v1/admin/refund-requests', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-refund-requests'); });
Route::get('api/v1/admin/refund-events', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-refund-events'); });
Route::get('api/v1/merchant/refund-requests/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-refund-requests',true); });
Route::get('api/v1/merchant/refund-requests', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-refund-requests'); });
Route::get('api/v1/merchant/refund-events', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-refund-events'); });
Route::post('api/v1/merchant/refund-requests/review', function (\think\Request $request) { return \app\AuthApi::reviewRefund($request); });
Route::get('api/v1/admin/shipments/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-shipments',true); });
Route::get('api/v1/admin/shipments', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-shipments'); });
Route::get('api/v1/admin/shipment-events', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-shipment-events'); });
Route::get('api/v1/merchant/shipments/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-shipments',true); });
Route::get('api/v1/merchant/shipments', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-shipments'); });
Route::get('api/v1/merchant/shipment-events', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-shipment-events'); });
Route::post('api/v1/merchant/shipments/ship', function (\think\Request $request) { return \app\AuthApi::shipOrder($request); });
require_once dirname(__DIR__) . '/app/AppMessagingService.php';
require_once dirname(__DIR__) . '/app/AppMessagingWrite.php';
require_once dirname(__DIR__) . '/app/MerchantChatController.php';
Route::get('api/v1/merchant/chat/sessions', function (\think\Request $request) { return \app\MerchantChatController::sessions($request); });
Route::get('api/v1/merchant/chat/sessions/:id/messages', function (\think\Request $request) { return \app\MerchantChatController::history($request); })->pattern(['id' => '[A-Za-z0-9_-]{1,36}']);
Route::post('api/v1/merchant/chat/sessions/:id/messages', function (\think\Request $request) { return \app\MerchantChatController::send($request); })->pattern(['id' => '[A-Za-z0-9_-]{1,36}']);
Route::get('api/v1/admin/supply-suppliers', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-supply-suppliers'); });
Route::get('api/v1/admin/supply-mappings', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-supply-mappings'); });
Route::get('api/v1/admin/supply-sync-drafts', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-supply-sync-drafts'); });
Route::get('api/v1/admin/supply-audit-events', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-supply-audit-events'); });
Route::get('api/v1/merchant/supply-suppliers', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-supply-suppliers'); });
Route::get('api/v1/merchant/supply-mappings', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-supply-mappings'); });
Route::get('api/v1/merchant/supply-sync-drafts', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-supply-sync-drafts'); });
Route::get('api/v1/merchant/supply-audit-events', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-supply-audit-events'); });
Route::get('api/v1/admin/reconciliation-drafts/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-reconciliation-drafts',true); });
Route::get('api/v1/admin/reconciliation-drafts', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-reconciliation-drafts'); });
Route::get('api/v1/merchant/reconciliation-drafts/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-reconciliation-drafts',true); });
Route::get('api/v1/merchant/reconciliation-drafts', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-reconciliation-drafts'); });
Route::get('api/v1/provider/overview', function (\think\Request $request) { return \app\AuthApi::read($request,'provider-overview'); });
Route::get('api/v1/provider/regions', function (\think\Request $request) { return \app\AuthApi::read($request,'provider-regions'); });
Route::get('api/v1/provider/teams', function (\think\Request $request) { return \app\AuthApi::read($request,'provider-teams'); });
Route::get('api/v1/provider/region-detail', function (\think\Request $request) { return \app\AuthApi::read($request,'provider-regions',true); });
Route::get('api/v1/provider/team-detail', function (\think\Request $request) { return \app\AuthApi::read($request,'provider-teams',true); });
Route::get('api/v1/admin/products/v2', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-products',false,true); });
Route::get('api/v1/admin/products/v2/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-products',true,true); });
require_once dirname(__DIR__) . '/app/AdminCatalogRead.php';
Route::get('api/v1/admin/products/v2/expanded', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-products',false,false,false,false,true); });
Route::get('api/v1/admin/products/v2/expanded/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-products',true,false,false,false,true); });
Route::get('api/v1/merchant/products/v2', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-products',false,true); });
Route::get('api/v1/merchant/products/v2/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-products',true,true); });
Route::get('api/v1/admin/users/v2/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-users',true,true); });
require_once dirname(__DIR__) . '/app/AdminUserRead.php';
Route::get('api/v1/admin/users/v2', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-users',false,false,true); });
Route::get('api/v1/admin/users/v2/profile', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-users',true,false,true); });
require_once dirname(__DIR__) . '/app/AdminUserBusinessRead.php';
Route::get('api/v1/admin/users/v2/business', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-users',false,false,false,true); });
Route::get('api/v1/admin/users/v2/tiers', function (\think\Request $request) { return \app\AuthApi::read($request,'admin-users',false,false,false,false,false,true); });
require_once dirname(__DIR__) . '/app/CatalogDraftInput.php';
require_once dirname(__DIR__) . '/app/CatalogDraftService.php';
Route::post('api/v1/admin/products/v2/drafts/save', function (\think\Request $request) { return \app\AuthApi::saveCatalogDraft($request); });
require_once dirname(__DIR__) . '/app/CatalogDraftRead.php';
Route::get('api/v1/admin/products/v2/drafts', function (\think\Request $request) { return \app\AuthApi::readCatalogDraft($request,'list'); });
Route::get('api/v1/admin/products/v2/drafts/detail', function (\think\Request $request) { return \app\AuthApi::readCatalogDraft($request,'detail'); });
Route::get('api/v1/admin/products/v2/drafts/prepare', function (\think\Request $request) { return \app\AuthApi::readCatalogDraft($request,'prepare'); });
Route::get('api/v1/admin/products/v2/drafts/options', function (\think\Request $request) { return \app\AuthApi::readCatalogDraft($request,'options'); });
Route::miss(function () {
    return json(['code' => 'NOT_FOUND', 'message' => 'Route not found'], 404);
});

require_once dirname(__DIR__) . '/app/CatalogImageUpload.php';
Route::post('api/v1/admin/products/v2/images/upload', function (\think\Request $request) { return \app\AuthApi::uploadCatalogImage($request); });

Route::get('api/v1/admin/products/v2/images', function (\think\Request $request) { return \app\AuthApi::readCatalogImage($request,false); });
Route::get('api/v1/admin/products/v2/images/content', function (\think\Request $request) { return \app\AuthApi::readCatalogImage($request,true); });
Route::get('api/v1/admin/products/v2/expanded/image', function (\think\Request $request) { return \app\AuthApi::readCatalogImage($request,true,true); });

require_once dirname(__DIR__) . '/app/CatalogPublicationScope.php';
require_once dirname(__DIR__) . '/app/CatalogProductCreation.php';
require_once dirname(__DIR__) . '/app/CatalogPublicationPreflight.php';
Route::get('api/v1/admin/products/v2/publication/preflight', function (\think\Request $request) { return \app\AuthApi::catalogPublicationPreflight($request); });

require_once dirname(__DIR__) . '/app/CatalogMediaRoleCandidate.php';
require_once dirname(__DIR__) . '/app/CatalogPublicationOperation.php';
require_once dirname(__DIR__) . '/app/CatalogPublicationExecute.php';
Route::post('api/v1/admin/products/v2/publication/execute', function (\think\Request $request) { return \app\AuthApi::executeCatalogPublication($request); });

Route::get('api/v1/merchant/products/detail', function (\think\Request $request) { return \app\AuthApi::read($request,'merchant-products',true); });

Route::post('api/v1/merchant/products/v2/drafts/save', function (\think\Request $request) { return \app\AuthApi::merchantCatalogDraft($request,'save'); });
Route::get('api/v1/merchant/products/v2/drafts', function (\think\Request $request) { return \app\AuthApi::merchantCatalogDraft($request,'list'); });
Route::get('api/v1/merchant/products/v2/drafts/detail', function (\think\Request $request) { return \app\AuthApi::merchantCatalogDraft($request,'detail'); });
Route::get('api/v1/merchant/products/v2/drafts/prepare', function (\think\Request $request) { return \app\AuthApi::merchantCatalogDraft($request,'prepare'); });
Route::get('api/v1/merchant/products/v2/drafts/options', function (\think\Request $request) { return \app\AuthApi::merchantCatalogDraft($request,'options'); });
Route::get('api/v1/merchant/products/v2/categories', function (\think\Request $request) { return \app\AuthApi::merchantCatalogCategory($request,'list'); });
Route::post('api/v1/merchant/products/v2/categories/save', function (\think\Request $request) { return \app\AuthApi::merchantCatalogCategory($request,'save'); });

Route::get('api/v1/admin/products/v2/brands', function (\think\Request $request) {
    return \app\AuthApi::adminPlatformBrand($request,'list');
});
Route::post('api/v1/admin/products/v2/brands/save', function (\think\Request $request) {
    return \app\AuthApi::adminPlatformBrand($request,'save');
});
Route::post('api/v1/admin/products/v2/brands/update', function (\think\Request $request) {
    return \app\AuthApi::adminPlatformBrand($request,'update');
});
Route::post('api/v1/admin/products/v2/brands/status', function (\think\Request $request) {
    return \app\AuthApi::adminPlatformBrand($request,'status');
});

Route::get('api/v1/admin/products/v2/categories', function (\think\Request $request) { return \app\AuthApi::adminCatalogCategory($request,'platform-list'); });
Route::get('api/v1/admin/products/v2/categories/detail', function (\think\Request $request) { return \app\AuthApi::adminCatalogCategory($request,'platform-detail'); });
Route::post('api/v1/admin/products/v2/categories/save', function (\think\Request $request) { return \app\AuthApi::adminCatalogCategory($request,'platform-save'); });
Route::post('api/v1/admin/products/v2/categories/update', function (\think\Request $request) { return \app\AuthApi::adminCatalogCategory($request,'platform-update'); });
Route::post('api/v1/admin/products/v2/categories/delete', function (\think\Request $request) { return \app\AuthApi::adminCatalogCategory($request,'platform-delete'); });
Route::post('api/v1/admin/products/v2/categories/images/upload', function (\think\Request $request) { return \app\AuthApi::uploadPlatformCategoryImage($request); });
Route::get('api/v1/admin/products/v2/categories/images/content', function (\think\Request $request) { return \app\AuthApi::readPlatformCategoryImage($request); });
Route::get('api/v1/admin/products/v2/shop-categories/merchants', function (\think\Request $request) { return \app\AuthApi::adminCatalogCategory($request,'merchants'); });
Route::get('api/v1/admin/products/v2/shop-categories', function (\think\Request $request) { return \app\AuthApi::adminCatalogCategory($request,'shop-list'); });
Route::post('api/v1/admin/products/v2/shop-categories/save', function (\think\Request $request) { return \app\AuthApi::adminCatalogCategory($request,'shop-save'); });
Route::post('api/v1/admin/products/v2/shop-categories/update', function (\think\Request $request) { return \app\AuthApi::adminCatalogCategory($request,'shop-update'); });
Route::post('api/v1/admin/products/v2/shop-categories/delete', function (\think\Request $request) { return \app\AuthApi::adminCatalogCategory($request,'shop-delete'); });
Route::post('api/v1/merchant/products/v2/images/upload', function (\think\Request $request) { return \app\AuthApi::merchantCatalogImage($request,'upload'); });
Route::get('api/v1/merchant/products/v2/images', function (\think\Request $request) { return \app\AuthApi::merchantCatalogImage($request,'list'); });
Route::get('api/v1/merchant/products/v2/images/content', function (\think\Request $request) { return \app\AuthApi::merchantCatalogImage($request,'content'); });
require_once dirname(__DIR__) . '/app/MerchantCatalogReviewCandidate.php';
Route::get('api/v1/merchant/products/v2/review-candidates', function (\think\Request $request) { return \app\AuthApi::merchantCatalogReview($request,'merchant','list'); });
Route::get('api/v1/merchant/products/v2/review-candidates/detail', function (\think\Request $request) { return \app\AuthApi::merchantCatalogReview($request,'merchant','detail'); });
Route::post('api/v1/merchant/products/v2/review-candidates/submit', function (\think\Request $request) { return \app\AuthApi::merchantCatalogReview($request,'merchant','submit'); });
Route::get('api/v1/admin/products/v2/review-candidates', function (\think\Request $request) { return \app\AuthApi::merchantCatalogReview($request,'admin','list'); });
Route::get('api/v1/admin/products/v2/review-candidates/detail', function (\think\Request $request) { return \app\AuthApi::merchantCatalogReview($request,'admin','detail'); });
require_once dirname(__DIR__) . '/app/MerchantCatalogReviewDecision.php';
Route::post('api/v1/admin/products/v2/review-candidates/decide', function (\think\Request $request) { return \app\AuthApi::decideMerchantCatalogReview($request); });
Route::post('api/v1/admin/products/v2/review-candidates/transfer', function (\think\Request $request) { return \app\AuthApi::transferMerchantCatalogReview($request); });
Route::post('api/v1/admin/products/v2/publication/create-reviewed', function (\think\Request $request) { return \app\AuthApi::createCatalogFromReviewedDraft($request); });
Route::post('api/v1/admin/products/sale-prepare', function (\think\Request $request) { return \app\AuthApi::prepareCatalogSale($request); });

require_once dirname(__DIR__) . '/app/AdminNotificationRead.php';
Route::get('api/v1/admin/notifications', function (\think\Request $request) { return \app\AuthApi::readNotifications($request); });
Route::get('api/v1/admin/notifications/detail', function (\think\Request $request) { return \app\AuthApi::readNotifications($request,true); });

require_once dirname(__DIR__) . '/app/ConsumerCatalogRead.php';
Route::get('api/v1/public/catalog/products', function (\think\Request $request) { return \app\AuthApi::publicCatalog($request,'list'); });
Route::get('api/v1/public/catalog/detail', function (\think\Request $request) { return \app\AuthApi::publicCatalog($request,'detail'); });
Route::get('api/v1/public/catalog/cover', function (\think\Request $request) { return \app\AuthApi::publicCatalog($request,'cover'); });
Route::get('api/v1/public/catalog/media', function (\think\Request $request) { return \app\AuthApi::publicCatalog($request,'media'); });
Route::get('api/v1/public/catalog/categories', function (\think\Request $request) { return \app\AuthApi::publicCatalog($request,'categories'); });
Route::get('api/v1/public/catalog/merchants', function (\think\Request $request) { return \app\AuthApi::publicCatalog($request,'merchants'); });
Route::get('api/v1/public/catalog/merchants/detail', function (\think\Request $request) { return \app\AuthApi::publicCatalog($request,'merchant-detail'); });
Route::get('api/v1/public/catalog/stores', function (\think\Request $request) { return \app\AuthApi::publicCatalog($request,'stores'); });
Route::get('api/v1/public/catalog/stores/detail', function (\think\Request $request) { return \app\AuthApi::publicCatalog($request,'store-detail'); });

Route::post('api/v1/admin/gift-zone/products/create', function (\think\Request $request) { return \app\GiftZoneAdminController::createPlatformGift($request); });
Route::get('api/v1/admin/gift-zone/create-options', function (\think\Request $request) { return \app\GiftZoneAdminController::createOptions($request); });
