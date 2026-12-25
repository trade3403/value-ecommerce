<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/app/CatalogDetailHtml.php';
require dirname(__DIR__).'/src/app/CatalogDraftInput.php';

use app\CatalogDetailHtml;
use app\CatalogDraftInput;

$dirty='<p onclick="alert(1)">你好<script>alert(1)</script></p><img src="https://evil.example/x.png" data-object-key="catalog-images/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png" alt="图"><img src=x onerror=alert(1)>';
$clean=CatalogDetailHtml::sanitize($dirty);
if($clean!=='<p>你好</p><img data-object-key="catalog-images/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png" alt="图">')throw new RuntimeException('sanitize '.$clean);
if(CatalogDetailHtml::sanitize($clean)!==$clean)throw new RuntimeException('roundtrip');
$media=CatalogDetailHtml::detailMedia($clean);
if($media!==[['object_key'=>'catalog-images/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png','alt_text'=>'图']])throw new RuntimeException('media');
$consumer=CatalogDetailHtml::consumerHtml($clean,'600122',['catalog-images/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png'=>'88']);
if($consumer!=='<p>你好</p><img src="/api/app/v1/products/600122/media/88" alt="图">')throw new RuntimeException('consumer '.$consumer);
try{CatalogDetailHtml::sanitize(str_repeat('a',20001));throw new RuntimeException('limit');}catch(InvalidArgumentException $e){}
$emptyAlt='<p><img data-object-key="catalog-images/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png" alt=""></p>';
$emptyClean=CatalogDetailHtml::sanitize($emptyAlt);
if($emptyClean!=='<p><img data-object-key="catalog-images/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png" alt=""></p>')throw new RuntimeException('empty alt '.$emptyClean);
$emptyMedia=CatalogDetailHtml::detailMedia($emptyClean);
if($emptyMedia!==[['object_key'=>'catalog-images/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png','alt_text'=>null]])throw new RuntimeException('empty alt media');
$singleQuote=CatalogDetailHtml::sanitize("<p><img data-object-key='catalog-images/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png' alt=''></p>");
if($singleQuote!=='<p><img data-object-key="catalog-images/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png" alt=""></p>')throw new RuntimeException('single quote '.$singleQuote);

$body=[
 'merchant_public_id'=>'shop-a','category_id'=>'1','platform_category_id'=>'2','brand_id'=>null,
 'name'=>'测试商品','subtitle'=>null,'summary'=>null,'unit_name'=>null,
 'skus'=>[['sku_code'=>'A1','spec_label'=>null,'price'=>'12.00','list_price'=>null]],
 'idempotency_key'=>'abcdefghijklmnop',
 'media'=>['cover_key'=>null,'gallery'=>[],'detail'=>[],'sku_images'=>[]],
 'detail_html'=>$dirty,
];
$parsed=CatalogDraftInput::parse(json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
if(($parsed['detail_html']??null)!==$clean)throw new RuntimeException('parse html');
if(($parsed['media']['detail']??null)!==$media)throw new RuntimeException('parse media');
echo "catalog detail html sanitizer passed\n";
