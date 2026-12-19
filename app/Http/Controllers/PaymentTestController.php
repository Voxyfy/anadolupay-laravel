<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;
use Voxyfy\AnadoluPay\DTO\CardData;
use Voxyfy\AnadoluPay\DTO\CreatePaymentData;
use Voxyfy\AnadoluPay\DTO\VerifyPaymentData;
use Voxyfy\AnadoluPay\Exceptions\InvalidSignatureException;
use Voxyfy\AnadoluPay\Exceptions\PaymentFailedException;
use Voxyfy\AnadoluPay\Exceptions\TransportException;
use Voxyfy\AnadoluPay\Facades\AnadoluPay;
use Voxyfy\AnadoluPay\Support\Money;

/**
 * Ödeme Önizleme
 *
 * AnadoluPay akışını uçtan uca denemek için basit bir arayüz:
 * form → banka 3D sayfası → dönüş sonucu.
 */
class PaymentTestController extends Controller
{
    /**
     * Ödemeyi başlatır ve müşteriyi bankaya yönlendirir.
     */
    public function pay(Request $request)
    {
        $validated = $request->validate([
            'driver' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'installment' => ['required', 'integer', 'min:1', 'max:12'],
            'payment_model' => ['required', 'string'],
            // Stripe kartı kendi ödeme sayfasında alır. Bu yüzden kart alanları
            // yalnızca diğer sağlayıcılarda zorunludur.
            'card_number' => ['nullable', 'required_unless:driver,stripe', 'string'],
            'expire_month' => ['nullable', 'required_unless:driver,stripe', 'string'],
            'expire_year' => ['nullable', 'required_unless:driver,stripe', 'string'],
            'cvv' => ['nullable', 'required_unless:driver,stripe', 'string'],
            'holder_name' => ['nullable', 'string'],
            'order_id' => ['nullable', 'string'],
            'pre_authorization' => ['nullable', 'boolean'],
        ]);

        // Sipariş numarasını Volt bileşeni üretir; böylece kullanıcı
        // ödemeyi başlatmadan önce numarayı görebilir ve sonra durum
        // sorgusunda aynı numarayı kullanabilir.
        $orderId = $validated['order_id'] ?: AnadoluPay::orderId();

        $stripe = $validated['driver'] === 'stripe';
        $returnUrl = route('payment.callback', ['order' => $orderId]);

        $data = new CreatePaymentData(
            // Tutarı kuruş cinsinden taşımak float yuvarlama hatalarını önler.
            amount: Money::fromDecimal($validated['amount']),
            currency: 'TRY',
            orderId: $orderId,
            customer: [
                'id' => $orderId,
                'name' => 'Test Kullanıcı',
                'email' => 'test@example.com',
                'phone' => '5350000000',
                'gsmNumber' => '+905350000000',
                'identityNumber' => '74300864791',
                'address' => 'Örnek Mah. Test Sok. No:1',
                'city' => 'Istanbul',
                'country' => 'Turkey',
                'zipCode' => '34000',
            ],
            /*
             * Bağlam dönüş adresinde taşınır, oturumda değil: bankanın
             * POST'u siteler arası olduğu için `SameSite=lax` çerezi
             * gönderilmez ve oturum boş gelir. Sağlayıcı adı olmadan
             * dönüşü hangi driver'ın doğrulayacağı bilinemez.
             */
            // Stripe oturum kimliğini dönüş adresindeki yer tutucuya kendisi yazar.
            // Yer tutucu `route()` içinden geçirilmez çünkü süslü parantezler
            // yüzde kodlanır ve Stripe onu tanımaz.
            successUrl: $stripe ? $returnUrl.'&session_id={CHECKOUT_SESSION_ID}' : $returnUrl,
            // Stripe iptal dönüşünde hiçbir veri göndermez. İptal olduğunu
            // adresteki işaretten anlarız.
            failUrl: $stripe ? $returnUrl.'&cancelled=1' : $returnUrl,
            card: $stripe ? null : new CardData(
                number: $validated['card_number'],
                expireMonth: $validated['expire_month'],
                expireYear: $validated['expire_year'],
                cvv: $validated['cvv'],
                holderName: $validated['holder_name'] ?: 'Test Kullanıcı',
            ),
            installment: (int) $validated['installment'],
            paymentModel: $validated['payment_model'],
            ip: $request->ip(),
            // Kutu yalnız ön provizyon sunan sürücülerde basılır. İşaretlenmezse
            // alan hiç gelmez ve ödeme eskisi gibi doğrudan tahsil edilir.
            preAuthorization: $request->boolean('pre_authorization'),
        );

        // Dönüşte hangi siparişi doğruladığımızı bilmek için saklıyoruz.
        session([
            'payment_context' => [
                'driver' => $validated['driver'],
                'order_id' => $orderId,
                'amount' => $validated['amount'],
                'currency' => 'TRY',
                'installment' => (int) $validated['installment'],
                'payment_model' => $validated['payment_model'],
            ],
        ]);

        /*
         * Bazı banka test ortamları çok yavaştır: Ziraat'in PayFlex preprod'u
         * MPI isteğine ~50-62 saniyede yanıt veriyor. PHP-FPM'in php.ini'den
         * gelen 30 saniyelik sınırı bu isteği ortasında kesiyor, tarayıcıda
         * 502 olarak görünüyor. Burada sınır kaldırılıyor.
         *
         * Not: nginx'in `fastcgi_read_timeout` değeri de yeterli olmalı;
         * Valet'in site conf'unda tanımlı değilse varsayılan 60 saniyedir ve
         * PHP hâlâ çalışırken bağlantıyı kesip 502 döndürür.
         */
        set_time_limit(0);

        try {
            $response = AnadoluPay::driver($validated['driver'])->createPayment($data);
        } catch (PaymentFailedException $e) {
            return $this->back('Banka isteği reddetti', $e->getMessage(), $e->context);
        } catch (TransportException $e) {
            // Belirsiz sonuç: işlem bankaya ulaşmış olabilir.
            return $this->back(
                $e->outcomeUncertain ? 'Bankaya ulaşıldı ama sonuç belirsiz' : 'Banka isteği reddetti',
                $e->getMessage(),
                $e->context + ['safe_to_retry' => $e->safeToRetry, 'sonuc_belirsiz' => $e->outcomeUncertain],
            );
        } catch (Throwable $e) {
            return $this->back('Beklenmeyen hata', $e->getMessage(), ['class' => $e::class]);
        }

        /*
         * Dönüşte gerekecek bağlamı sipariş numarasıyla önbelleğe alıyoruz.
         * Oturuma güvenilemez: bankanın dönüş POST'u siteler arası olduğu
         * için `SameSite=lax` çerezi gönderilmez. Moka'nın `code_for_hash`
         * değeri olmadan dönüş sonucu okunamaz.
         */
        Cache::put("anadolupay:order:{$orderId}", [
            'driver' => $validated['driver'],
            'order_id' => $orderId,
            'amount' => $validated['amount'],
            'currency' => 'TRY',
            'installment' => (int) $validated['installment'],
            // Paket ödeme modelini dönüşten değil bu bağlamdan okur. Verilmezse
            // klasik 3D sayıp provizyona gider.
            'payment_model' => $validated['payment_model'],
            'code_for_hash' => $response->raw['code_for_hash'] ?? null,
            // Stripe dönüş adresinde oturum kimliği gelmezse bu değer kullanılır.
            'session_id' => $stripe ? $response->paymentId : null,
        ], now()->addMinutes(30));

        // Sadece yönlendirme URL'i döndüyse (Tosla 3D Host gibi) oraya git.
        if (! $response->requiresForm() && $response->redirectUrl !== null) {
            return redirect()->away($response->redirectUrl);
        }

        if (! $response->requiresForm()) {
            return $this->back(
                'Banka 3D içeriği döndürmedi',
                'Yanıtta ne form alanı ne de HTML var.',
                $response->raw,
            );
        }

        // toHtmlForm() hem form alanlarını hem hazır HTML sayfasını ele alır.
        return response($response->toHtmlForm());
    }

    /**
     * Bankanın 3D dönüşünü doğrular ve sonucu gösterir.
     */
    public function callback(Request $request)
    {
        $orderId = $request->query('order');

        // Önce önbellek (çerezden bağımsız), sonra oturum.
        $context = ($orderId !== null ? Cache::get("anadolupay:order:{$orderId}") : null)
            ?? session('payment_context', []);

        /*
         * Sürücü adresten değil, ödeme başlatılırken saklanan bağlamdan
         * gelir. Adresten okunsaydı dönüş, siparişin açıldığı sürücüden
         * başkasıyla (örneğin her şeyi onaylayan `fake` ile) doğrulatılabilirdi.
         */
        $driver = $context['driver'] ?? null;

        if (! is_string($driver) || $driver === '') {
            return $this->result('bilinmiyor', 'Bu sipariş için saklanan ödeme bağlamı yok', false);
        }

        /*
         * Yalnızca POST gövdesi: `all()` sorgu dizgisindeki `driver` ve
         * `order` parametrelerini de katardı ve bankanın imzalamadığı bu
         * alanlar hash doğrulamasını bozardı.
         */
        $payload = $request->post();

        if ($driver === 'stripe') {
            if ($request->boolean('cancelled')) {
                return $this->result(
                    driver: $driver,
                    message: 'Ödeme iptal edildi',
                    success: false,
                    detail: [
                        'order_id' => $context['order_id'] ?? $orderId,
                        'neden' => 'Stripe ödeme sayfasından ödeme yapılmadan dönüldü',
                    ],
                );
            }

            // Stripe dönüşü GET ile gelir ve gövde taşımaz. Oturum kimliği
            // sorgu dizgisinden alınır. Paket bu değere güvenmez, oturumu
            // Stripe sunucusundan okuyup tutarı ve siparişi karşılaştırır.
            $payload = ['session_id' => $request->query('session_id') ?? $context['session_id'] ?? null];
        }

        try {
            $result = AnadoluPay::driver($driver)->verify(new VerifyPaymentData(
                payload: $payload,
                headers: $request->headers->all(),
                rawBody: $request->getContent(),
                order: [
                    // Oturum gelmediğinde sipariş numarası da adresten okunur.
                    'id' => $request->query('order') ?? $context['order_id'] ?? null,
                    'amount' => $context['amount'] ?? null,
                    'currency' => $context['currency'] ?? 'TRY',
                    'installment' => $context['installment'] ?? 1,
                    'payment_model' => $context['payment_model'] ?? null,
                    'ip' => $request->ip(),
                    // Moka dönüş sonucunu yalnızca bu değerle okuyabilir.
                    'code_for_hash' => $context['code_for_hash'] ?? null,
                ],
            ));
        } catch (InvalidSignatureException $e) {
            // Context sayfaya basılmaz. İmza ayrıntısı dışarı verilirse sahte
            // dönüş hazırlamak isteyen birine yol gösterir.
            return $this->result($driver, 'İmza doğrulanamadı', false, $payload);
        } catch (TransportException $e) {
            return $this->result(
                $driver,
                $e->outcomeUncertain ? 'Bankaya ulaşıldı ama sonuç belirsiz' : 'Banka isteği reddetti — işlem gerçekleşmedi',
                false,
                $payload,
                $e->context + ['sonuc_belirsiz' => $e->outcomeUncertain],
            );
        } catch (Throwable $e) {
            return $this->result($driver, $e->getMessage(), false, $payload, ['class' => $e::class]);
        }

        return $this->result(
            driver: $driver,
            message: $result->success ? 'Ödeme başarılı' : 'Ödeme alınamadı',
            success: $result->success,
            payload: $payload,
            detail: [
                'payment_id' => $result->paymentId,
                'status' => $result->status,
                'order_id' => $request->query('order') ?? $context['order_id'] ?? null,
            ],
            raw: $result->raw,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function back(string $title, string $message, array $context = [])
    {
        Log::warning('AnadoluPay önizleme hatası', ['title' => $title, 'message' => $message]);

        return redirect()->route('payment.preview')->with('payment_error', [
            'success' => false,
            'title' => $title,
            'message' => $message,
            'detail' => $context,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $detail
     * @param  array<string, mixed>  $raw
     */
    protected function result(
        string $driver,
        string $message,
        bool $success,
        array $payload = [],
        array $detail = [],
        array $raw = [],
    ) {
        return view('payment.result', [
            'driver' => $driver,
            'message' => $message,
            'success' => $success,
            'payload' => $payload,
            'detail' => $detail,
            'raw' => $raw,
        ]);
    }
}
