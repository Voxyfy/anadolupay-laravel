# anadolupay-laravel

`voxyfy/anadolupay` paketinin elle denendiği örnek Laravel uygulaması:
`/payment` sayfasından ödeme başlatılır, banka dönüşü `/payment/callback`
rotasında doğrulanır.

## Uyarı

**Yalnız test kimlik bilgileriyle kullanın.** Banka dönüşünü alabilmek için
uygulamayı tünelle (ngrok vb.) dışarı açtığınızda `.env`'ye canlı anahtar
koymayın: `/payment` sayfasındaki ödeme, iade ve iptal işlemlerinde kimlik
doğrulaması yok, adresi bilen herkes yapılandırılmış hesapla işlem yapabilir.

## Stripe

`.env` dosyasına `STRIPE_SECRET_KEY` olarak bir test anahtarı (`sk_test_` önekli)
yazıp `php artisan config:clear` çalıştırın. `/payment` sayfasında sağlayıcı
olarak `stripe` seçildiğinde ödeme modeli 3D Host olur ve kart alanları
kaybolur. Kart Stripe'ın kendi sayfasında girilir, test kartı
`4242 4242 4242 4242` numarasıdır.

Ödeme sonrası işlemlerde ödeme numarası olarak sonuç sayfasındaki `pi_` ile
başlayan değer kullanılır. Durum sorgusu da sipariş numarasıyla değil bu
değerle yapılır. `STRIPE_WEBHOOK_SECRET` yalnız webhook denemesi için gerekir,
tarayıcı dönüşüyle yapılan doğrulama onsuz çalışır.
