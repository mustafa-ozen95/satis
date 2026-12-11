<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserIdentity;
use App\Services\Identity\AccountMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Merkezde erişimi kalkan kişi BURADA DA kalmaz.
 *
 * Girişte bakmak yetmez: değişiklik, kişi hiç giriş yapmadan da olur ve
 * o sırada oturumu açıksa panelde gezinmeye devam ederdi.
 */
class CenterAccessRevokedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'identity.enabled' => true,
            'identity.configured' => true,
            'identity.url' => 'https://merkez.test',
            'identity.client_id' => 'istemci',
            'identity.client_secret' => 'sir',
        ]);

        Cache::flush();
    }

    private function merkeziBagliKullanici(string $konu = 'kimlik-1'): User
    {
        $kullanici = User::factory()->create();

        UserIdentity::create([
            'user_id' => $kullanici->id,
            'provider' => AccountMatcher::SAGLAYICI,
            'subject' => $konu,
            'email' => 'kisi@ornek.test',
        ]);

        return $kullanici;
    }

    public function test_merkez_giremez_derse_hesap_kapanir_ve_oturum_biter(): void
    {
        $kullanici = $this->merkeziBagliKullanici();

        Http::fake(['merkez.test/api/identity-status' => Http::response([
            'identities' => ['kimlik-1' => ['status' => 'askida', 'can_enter' => false]],
        ])]);

        $this->actingAs($kullanici)->get(route('quote.create'))->assertRedirect(route('login'));

        $this->assertFalse($kullanici->fresh()->aktif);
        $this->assertGuest();
    }

    /**
     * Merkezde SİLİNEN kimlik burada da silinir; askıdaki yalnızca kapanır
     * (yukarıdaki test). Eskiden silinen de kapatılıyor ve kullanıcı
     * listesinde durmaya devam ediyordu. Etkinlik kaydı silmeyi taşır.
     */
    public function test_merkezde_silinen_hesap_burada_da_silinir(): void
    {
        $kullanici = $this->merkeziBagliKullanici();

        Http::fake(['merkez.test/api/identity-status' => Http::response([
            'identities' => ['kimlik-1' => ['status' => 'missing', 'role' => null]],
        ])]);

        $this->artisan('identity:sync')->assertSuccessful();

        $this->assertNull($kullanici->fresh(), 'Merkezde silinen hesap burada da silinmeli.');
        $this->assertDatabaseMissing('user_identities', ['subject' => 'kimlik-1']);
        $this->assertDatabaseHas('activity_logs', ['tur' => 'kullanici_sil', 'user_id' => $kullanici->id]);
    }

    /** Üyelik gider, YAPILAN İŞ KALIR: konuşma ve mesajları silinmez, sahibin adı satırda durur. */
    public function test_silinen_hesabin_konusmalari_ve_mesajlari_kalir(): void
    {
        $kullanici = $this->merkeziBagliKullanici();
        $konusma = $kullanici->conversations()->create(['ilk_talep' => 'Deneme talebi']);
        $konusma->messages()->create(['role' => 'user', 'content' => 'Merhaba']);

        Http::fake(['merkez.test/api/identity-status' => Http::response([
            'identities' => ['kimlik-1' => ['status' => 'missing', 'role' => null]],
        ])]);

        $this->artisan('identity:sync')->assertSuccessful();

        $this->assertNull($kullanici->fresh());
        $taze = $konusma->fresh();
        $this->assertNotNull($taze, 'Konuşma hesapla birlikte silinmemeli.');
        $this->assertNull($taze->user_id);
        $this->assertSame($kullanici->name, $taze->sahip_adi);
        $this->assertSame($kullanici->name, $taze->sahip);
        $this->assertSame(1, $taze->messages()->count());
    }

    public function test_merkez_erisilemezse_kimse_atilmaz(): void
    {
        $kullanici = $this->merkeziBagliKullanici();

        /* Merkez düştüğü gün buraya girilebilmeli: "sorulamadı" ≠ "erişimi yok". */
        Http::fake(['merkez.test/api/identity-status' => Http::response('', 500)]);

        $this->actingAs($kullanici)->get(route('quote.create'))->assertOk();

        $this->assertTrue($kullanici->fresh()->aktif);
    }

    public function test_yanitta_anilmayan_kimlige_dokunulmaz(): void
    {
        $kullanici = $this->merkeziBagliKullanici();

        /* Merkez o kimliği hiç anmadıysa elimizde bilgi yok demektir. */
        Http::fake(['merkez.test/api/identity-status' => Http::response(['identities' => []])]);

        $this->actingAs($kullanici)->get(route('quote.create'))->assertOk();

        $this->assertTrue($kullanici->fresh()->aktif);
    }

    public function test_merkez_geri_acinca_hesap_da_acilir(): void
    {
        $kullanici = $this->merkeziBagliKullanici();
        $kullanici->forceFill(['aktif' => false])->save();

        Http::fake(['merkez.test/api/identity-status' => Http::response([
            /* Rol de gerekiyor: merkez "can_enter" dese bile rolü izinli olmalı. */
            'identities' => ['kimlik-1' => ['status' => 'etkin', 'can_enter' => true, 'role' => 'muhasebe']],
        ])]);

        $this->artisan('identity:sync')->assertSuccessful();

        $this->assertTrue($kullanici->fresh()->aktif);
    }

    public function test_merkeze_hic_baglanmamis_hesap_sorulmaz(): void
    {
        $kullanici = User::factory()->create();

        Http::fake();

        $this->actingAs($kullanici)->get(route('quote.create'))->assertOk();

        /*
         * "Hiç istek gitmesin" DENMEZ: sayfanın kendisi bilgi bankasına
         * (Chroma) bakıyor ve o istek buranın konusu değil. Sınamanın iddiası
         * dar: merkezle bağı olmayan hesap için MERKEZE sorulmaz.
         */
        Http::assertNotSent(fn ($istek) => str_contains($istek->url(), 'merkez.test'));
    }
}
