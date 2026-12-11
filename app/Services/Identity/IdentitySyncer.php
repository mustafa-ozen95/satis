<?php

declare(strict_types=1);

namespace App\Services\Identity;

use App\Models\Role;
use App\Models\User;
use App\Models\UserIdentity;
use App\Services\ActivityRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Merkezdeki değişikliği YEREL hesaba taşır.
 *
 * NEDEN VAR: merkezde birinin hesabı askıya alınınca ya da silinince buradaki
 * kopya eskiyordu. O kişi merkeze giremediği hâlde burada erişmeye devam
 * ediyordu. GİRİŞTE BAKMAK YETMEZ: değişiklik, kişi hiç giriş yapmadan da
 * olur.
 *
 * TEK YÖN: merkez söyler, burası uygular. Buradan merkeze hiçbir şey
 * yazılmaz; yazılsaydı iki kaynak birbirini ezerdi.
 *
 * MERKEZDE SİLİNEN BURADA DA SİLİNİR; askıya alınan ya da rolü kapsam dışına
 * çıkan yalnızca KAPATILIR. Eskiden silinen de kapatılıyordu ve merkezde
 * olmayan kişi buradaki kullanıcı listesinde durmaya devam ediyordu.
 * Etkinlik kaydı kalır (user_id yabancı anahtar değildir, satır yapanın
 * adını taşır). KONUŞMALARI DA KALIR: user_id NULL olur, sahibin adı satıra
 * yazılır (bkz. konusma_sahibi_silinince_kalir göçü, User::booted); üyelik
 * gider, yapılan iş kalır (kullanıcı kararı, 2026-12-11).
 *
 * KAPIYI MERKEZ TUTAR. Hangi rolün bu panele girebileceği merkezdeki
 * İstemciler ekranında yazılı; rolü listeden çıkan kişiye merkez "giremez"
 * demeye başlar ve bu tur onu burada da kapatır.
 *
 * ROLDEN YETKİ TÜRETİLMEZ. Bu panelde yetki kişiye özeldir (perm_teklif /
 * perm_bilgi / perm_fiyat) ve yöneticinin verdiği şeydir. Merkezde rol
 * dağıtabilen biri, buradaki hiçbir yöneticinin haberi olmadan kendini
 * burada yetkilendirememeli.
 *
 * YÖNETİCİLİK DE DEVROLMAZ. Merkezde rol dağıtabilen biri, buradaki hiçbir
 * yöneticinin haberi olmadan kendini burada yönetici yapabilirdi.
 */
class IdentitySyncer
{
    public function __construct(private CenterClient $merkez) {}

    /**
     * Merkeze bağlı bütün hesapları eşitler.
     *
     * @return array{sorulan: int, kapatilan: int, acilan: int, silinen: int}
     */
    public function sync(): array
    {
        $baglar = UserIdentity::with('user')
            ->where('provider', AccountMatcher::SAGLAYICI)
            ->get()
            ->filter(fn (UserIdentity $bag): bool => $bag->user !== null);

        $sayac = ['sorulan' => $baglar->count(), 'kapatilan' => 0, 'acilan' => 0, 'silinen' => 0];

        if ($baglar->isEmpty()) {
            return $sayac;
        }

        $durumlar = $this->merkez->identityStatuses($baglar->pluck('subject')->all());

        foreach ($baglar as $bag) {
            /*
             * YANIT GELMEYEN KİMLİĞE DOKUNULMAZ.
             *
             * Merkez o kimliği yanıtta hiç anmadıysa elimizde bilgi yok
             * demektir; "bilmiyorum"u "yok" saymak, merkezdeki bir aksaklıkta
             * bütün kadroyu panelden atmak olurdu.
             */
            if (! isset($durumlar[$bag->subject])) {
                continue;
            }

            $sonuc = $this->apply($bag->user, (array) $durumlar[$bag->subject]);

            $sayac['kapatilan'] += (int) $sonuc['kapatildi'];
            $sayac['acilan'] += (int) $sonuc['acildi'];
            $sayac['silinen'] += (int) ($sonuc['silindi'] ?? false);
        }

        return $sayac;
    }

    /**
     * Tek bir hesabı merkezdeki durumuna getirir.
     *
     * MERKEZ HER İKİ YÖNDE DE EZER. Yalnızca kapatsaydı, merkezde geri açılan
     * hesap burada kapalı kalır ve kimse hangisinin doğru olduğunu bilemezdi.
     *
     * @param  array{status?: string, can_enter?: bool, role?: ?string}  $durum
     * @return array{kapatildi: bool, acildi: bool, silindi?: bool}
     */
    public function apply(User $kullanici, array $durum): array
    {
        /*
         * "missing" merkezin AÇIKÇA "bu kimlik yok" demesidir (silindi).
         * Yanıtta hiç anılmayan kimlik buraya gelmez (bkz. sync): bilgi
         * yokluğu silme sebebi değildir.
         */
        if (($durum['status'] ?? null) === 'missing') {
            $this->delete($kullanici);

            return ['kapatildi' => false, 'acildi' => false, 'silindi' => true];
        }

        /*
         * "GİREBİLİR" SORAN UYGULAMAYA GÖREDİR.
         *
         * Merkez yanıtı bu panele göre veriyor: hesabın durumu açık olsa bile
         * rolü bu uygulamanın listesinde değilse "giremez" döner
         * (bkz. merkezdeki KimlikDurumuController). Panelin ayrıca kendi rol
         * listesini tutmasına gerek yok.
         */
        $girebilir = (bool) ($durum['can_enter'] ?? false);

        /*
         * ROL HER DURUMDA eşitlenir — kapalı hesabınki de.
         *
         * Atlansaydı, merkezden geri açılan bir hesap eski rolüyle açılırdı.
         * Slug'lar kardeş panellerde de aynı: merkezdeki rol burada da aynı
         * slug'la görünmeli. Bu, kimliğin kendisidir; yetki ayrı.
         */
        $this->updateRole($kullanici, $durum['role'] ?? null);

        if (! $girebilir && $kullanici->aktif) {
            $kullanici->forceFill(['aktif' => false])->save();

            Log::info('Merkezde erişimi kalktı, hesap kapatıldı.', [
                'kullanici' => $kullanici->email,
                'merkezdeki_durum' => (string) ($durum['status'] ?? 'bilinmiyor'),
                'merkezdeki_rol' => (string) ($durum['role'] ?? 'rolsüz'),
            ]);

            return ['kapatildi' => true, 'acildi' => false];
        }

        if ($girebilir && ! $kullanici->aktif) {
            $kullanici->forceFill(['aktif' => true])->save();

            Log::info('Merkezde erişimi geri geldi, hesap açıldı.', [
                'kullanici' => $kullanici->email,
            ]);

            return ['kapatildi' => false, 'acildi' => true];
        }

        return ['kapatildi' => false, 'acildi' => false];
    }

    /**
     * Merkezde silinen hesap buradan da silinir.
     *
     * Kayıt ÖNCE yazılır: silinen hesabın adı sonradan okunamaz. Kimlik bağı
     * ve izin istekleri kullanıcıyla birlikte gider (cascade); KONUŞMALARI
     * KALIR. Açık oturumu varsa ilk istekte düşer.
     */
    private function delete(User $kullanici): void
    {
        DB::transaction(function () use ($kullanici): void {
            app(ActivityRecorder::class)->log(
                'kullanici_sil',
                "Merkezde silindi, hesap buradan da silindi: {$kullanici->email} · {$kullanici->name}",
                kim: $kullanici,
            );

            $kullanici->delete();
        });

        Log::info('Merkezde silindi, hesap buradan da silindi.', ['kullanici' => $kullanici->email]);
    }

    /**
     * Merkezdeki rol değiştiyse buradaki de değişir.
     *
     * Slug'lar kardeş panellerde de aynı: merkezdeki rol burada da aynı
     * slug'la görünmeli. Bu, kimliğin kendisidir — yetki ayrı ve kişiye
     * özeldir.
     *
     * Karşılığı olmayan slug'a DOKUNULMAZ: tanınmayan bir rolü varsayılana
     * çevirmek, kimsenin istemediği bir anda birinin kimliğini değiştirmek
     * olurdu. Yöneticilik yalnızca `identity.yonetici_devri` açıkken geçer;
     * merkezde rol dağıtabilen biri, buradaki hiçbir yöneticinin haberi
     * olmadan kendini burada da yönetici yapamamalı.
     */
    private function updateRole(User $kullanici, ?string $slug): void
    {
        if (blank($slug)) {
            return;
        }

        /*
         * PANELDE ELLE VERİLEN ROLE DOKUNULMAZ.
         *
         * Bir kişi yalnızca bu panelde farklı bir rolde olabilir; merkezde
         * başka bir rolde olan biri satışın yöneticisi olabilir. İşaret olmasaydı
         * yönetici rolü değiştirir, bir sonraki turda bu tur onu sessizce
         * geri alırdı.
         */
        if ($kullanici->rol_yerel) {
            return;
        }

        $rol = Role::where('slug', $slug)->first();

        if ($rol === null || $kullanici->rol_id === $rol->id) {
            return;
        }

        if ($rol->yonetici && ! config('identity.admin_takeover')) {
            return;
        }

        $eski = $kullanici->rol?->slug ?? 'rolsüz';

        $kullanici->forceFill(['rol_id' => $rol->id])->save();

        Log::info('Merkezdeki rol buraya işlendi.', [
            'kullanici' => $kullanici->email,
            'rol' => "{$eski} → {$rol->slug}",
        ]);
    }
}
