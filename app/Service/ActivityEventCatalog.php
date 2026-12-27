<?php

namespace App\Service;

/**
 * Every dropshipper-panel action that can be tracked: code => [section, Bangla label].
 *
 * To add one: add a line here, run `php artisan activity:sync-types` (the nightly rollup also
 * does it), then call track('the.code') in the panel. Codes the server does not know are ignored.
 *
 * Actions that already have their own table (orders, cart adds, top-ups, withdraw requests,
 * landing pages, ecommerce leads, support tickets, contact clicks, product opens) are NOT here:
 * the reports keep counting those from their own tables.
 */
class ActivityEventCatalog
{
    public const SECTIONS = [
        'page' => 'পেজ ভিজিট',
        'catalog' => 'পণ্য খোঁজা',
        'product' => 'প্রোডাক্ট ডিটেইলস',
        'order' => 'কার্ট, চেকআউট ও অর্ডার',
        'money' => 'টাকা-পয়সা',
        'growth' => 'গ্রোথ টুলস',
        'other' => 'অন্যান্য',
    ];

    public const PAGE_VIEW = 'page.view';

    public const TYPES = [
        // A. Page visits (the page itself is in page_id)
        'page.view' => ['page', 'পেজ ভিজিট'],
        'product.section_seen' => ['product', 'প্রোডাক্ট পেজের সেকশন দেখা'],

        // B. Finding products
        'catalog.category_select' => ['catalog', 'ক্যাটাগরি বাছাই'],
        'catalog.search' => ['catalog', 'পণ্য সার্চ'],
        'product.favourite_add' => ['catalog', 'ফেভারিটে যোগ'],
        'product.favourite_remove' => ['catalog', 'ফেভারিট থেকে বাদ'],
        'product.quick_order_open' => ['catalog', 'কুইক অর্ডার খোলা'],

        // C. Product details page
        'product.download_assets' => ['product', 'ছবি/অ্যাসেট ডাউনলোড'],
        'product.copy_title' => ['product', 'টাইটেল কপি'],
        'product.copy_description' => ['product', 'ডেসক্রিপশন কপি'],
        'product.tab_open' => ['product', 'ট্যাব খোলা'],
        'product.video_play' => ['product', 'ভিডিও প্লে'],
        'product.video_copy_link' => ['product', 'ভিডিও লিংক কপি'],
        'product.video_download' => ['product', 'ভিডিও ডাউনলোড'],
        'social.copy_caption' => ['product', 'সোশ্যাল ক্যাপশন কপি'],
        'social.platform_switch' => ['product', 'সোশ্যাল প্ল্যাটফর্ম বদল'],
        'social.preview_device' => ['product', 'সোশ্যাল প্রিভিউ (মোবাইল/ডেস্কটপ)'],
        'qa.copy_answer' => ['product', 'Q&A উত্তর কপি'],
        'qa.expand' => ['product', 'Q&A প্রশ্ন খোলা'],
        'facebook.post_open' => ['product', 'Facebook পোস্ট উইন্ডো খোলা'],
        'facebook.post_publish' => ['product', 'Facebook-এ পোস্ট'],
        'product.variant_select' => ['product', 'ভ্যারিয়েন্ট বাছাই'],

        // D. Cart, checkout, orders
        'cart.qty_change' => ['order', 'কার্টে পরিমাণ বদল'],
        'cart.item_remove' => ['order', 'কার্ট থেকে বাদ'],
        'cart.note_save' => ['order', 'কার্টে নোট'],
        'checkout.item_edit' => ['order', 'চেকআউটে আইটেম এডিট'],
        'checkout.item_remove' => ['order', 'চেকআউট থেকে বাদ'],
        'checkout.back_to_edit' => ['order', 'চেকআউট: আবার এডিট'],
        'orders.search' => ['order', 'অর্ডার সার্চ'],
        'orders.voice_search' => ['order', 'অর্ডার ভয়েস সার্চ'],
        'orders.filter' => ['order', 'অর্ডার ফিল্টার'],
        'order.track_click' => ['order', 'অর্ডার ট্র্যাক বাটন'],
        'order.copy_consignment' => ['order', 'কনসাইনমেন্ট আইডি কপি'],
        'order.pay_advance_open' => ['order', 'অ্যাডভান্স পেমেন্ট খোলা'],
        'tracking.search' => ['order', 'ট্র্যাক অর্ডার সার্চ'],

        // E. Money
        'wallet.recharge_open' => ['money', 'রিচার্জ উইন্ডো খোলা'],
        'payout.invoice_view' => ['money', 'পেআউট ইনভয়েস দেখা'],
        'payment_account.add' => ['money', 'পেমেন্ট অ্যাকাউন্ট যোগ'],
        'payment_account.edit' => ['money', 'পেমেন্ট অ্যাকাউন্ট এডিট'],
        'payment_account.delete' => ['money', 'পেমেন্ট অ্যাকাউন্ট মুছে ফেলা'],

        // F. Growth tools
        'store.profile_save' => ['growth', 'স্টোর প্রোফাইল সেভ'],
        'store.tab_change' => ['growth', 'স্টোর ট্যাব বদল'],
        'fbpage.connect_start' => ['growth', 'Facebook পেজ কানেক্ট শুরু'],
        'fbpage.reconnect' => ['growth', 'Facebook পেজ রিকানেক্ট'],
        'fbpage.disconnect' => ['growth', 'Facebook পেজ ডিসকানেক্ট'],
        'fbpage.check' => ['growth', 'Facebook পেজ চেক'],
        'claude.copy_address' => ['growth', 'Claude সংযোগের ঠিকানা কপি'],
        'claude.open' => ['growth', 'Claude খোলা'],
        'claude.ask' => ['growth', 'Claude-এর জন্য প্রশ্ন বাছাই'],
        'claude.disconnect' => ['growth', 'Claude সংযোগ বন্ধ'],
        // Saved by the server (ConnectorAuthService), not sent by the panel
        'claude.connected' => ['growth', 'Claude যুক্ত হয়েছে'],
        'claude.connect_failed' => ['growth', 'Claude যুক্ত করা যায়নি'],
        'claude.used' => ['growth', 'Claude দিয়ে তথ্য দেখা (দিনে একবার গণনা)'],
        'website.save' => ['growth', 'ওয়েবসাইট (API) সেটিংস সেভ'],
        'website.copy_key' => ['growth', 'API কী / সিক্রেট কপি'],
        'website.regenerate_secret' => ['growth', 'সিক্রেট নতুন করে তৈরি'],
        'website.test_webhook' => ['growth', 'ওয়েবহুক টেস্ট'],
        'ecom.device_preview' => ['growth', 'ইকমার্স ওয়েবসাইট প্রিভিউ বদল'],
        'team.copy_link' => ['growth', 'রেফারেল লিংক কপি'],
        'team.share' => ['growth', 'রেফারেল লিংক শেয়ার'],
        'partnership.preview' => ['growth', 'মার্কেটার কোড প্রিভিউ'],
        'partnership.accept' => ['growth', 'মার্কেটার পার্টনারশিপ গ্রহণ'],
        'partnership.end' => ['growth', 'মার্কেটার পার্টনারশিপ শেষ'],
        'experts.profile_open' => ['growth', 'এক্সপার্ট প্রোফাইল খোলা'],
        'experts.hire_request' => ['growth', 'এক্সপার্ট হায়ার রিকোয়েস্ট'],
        'hires.message_send' => ['growth', 'হায়ারে মেসেজ'],
        'hires.rate' => ['growth', 'হায়ারে রেটিং'],
        'hires.status_change' => ['growth', 'হায়ার স্ট্যাটাস বদল'],
        'sourcing.submit' => ['growth', 'সোর্সিং রিকোয়েস্ট'],
        'campaign.open' => ['growth', 'ক্যাম্পেইন প্রোডাক্ট খোলা'],
        'campaign.answer' => ['growth', 'ক্যাম্পেইন প্রোডাক্টে উত্তর'],
        'takecare.submit' => ['growth', 'Take Care ফর্ম জমা'],
        'takecare.task_update' => ['growth', 'Take Care টাস্ক আপডেট'],
        'leaderboard.period_change' => ['growth', 'লিডারবোর্ড সময় বদল'],
        'leaderboard.custom_date' => ['growth', 'লিডারবোর্ড কাস্টম তারিখ'],
        'content.search' => ['growth', 'Facebook কনটেন্ট সার্চ'],
        'assistant.query_click' => ['growth', 'প্রোডাক্ট অ্যাসিস্ট্যান্ট প্রশ্ন'],
        'learning.video_play' => ['growth', 'লার্নিং ভিডিও প্লে'],

        // G. Other
        'home.shortcut' => ['other', 'হোম পেজের শর্টকাট'],
        'notification.click' => ['other', 'নোটিফিকেশন ক্লিক'],
        'support.ticket_edit' => ['other', 'সাপোর্ট টিকিট এডিট'],
        'auth.logout' => ['other', 'লগআউট'],
    ];
}
