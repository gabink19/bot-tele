<?php

namespace App\Helpers;
use Illuminate\Support\Facades\Log;

class Util
{
    public static function CheckTanggalMerah($value) {
        $array = json_decode(file_get_contents(env("TANGGAL_MERAH")), true);
    
        if(isset($array[$value]))
            return true;
        else
            return false;
    }

    /** Cache kalender libur V2 per request supaya tidak fetch berulang. */
    private static $hariLiburV2 = null;

    /**
     * Kalender libur nasional + cuti bersama (format key 'Y-m-d').
     * Sumber V1 (TANGGAL_MERAH) sudah deprecated dan berhenti di 2024.
     * Jika gagal fetch, return [] sehingga hanya akhir pekan yang dianggap libur.
     */
    public static function getHariLiburV2()
    {
        if (self::$hariLiburV2 !== null) {
            return self::$hariLiburV2;
        }

        $url = env('TANGGAL_MERAH_V2', 'https://raw.githubusercontent.com/guangrei/APIHariLibur_V2/main/calendar.json');
        $context = stream_context_create(['http' => ['timeout' => 10]]);
        $raw = @file_get_contents($url, false, $context);
        $data = $raw !== false ? json_decode($raw, true) : null;

        if (!is_array($data)) {
            Log::warning('Gagal mengambil kalender libur V2');
            $data = [];
        }

        return self::$hariLiburV2 = $data;
    }

    /**
     * Apakah tanggal ini BUKAN hari kerja untuk keperluan gajian:
     * akhir pekan, libur nasional, atau cuti bersama Idul Fitri / Natal.
     * Cuti bersama lain (Imlek, Nyepi, dsb) tetap dihitung hari kerja.
     */
    public static function isLiburGajian(\Carbon\Carbon $tanggal)
    {
        if ($tanggal->isWeekend()) {
            return true;
        }

        $libur = self::getHariLiburV2();
        $item = $libur[$tanggal->format('Y-m-d')] ?? null;
        if (!is_array($item) || empty($item['holiday'])) {
            return false;
        }

        $summary = $item['summary'][0] ?? '';
        $isCutiBersama = stripos($summary, 'Cuti Bersama') !== false
            || stripos($summary, 'Joint Holiday') !== false;

        if (!$isCutiBersama) {
            return true;
        }

        return stripos($summary, 'Idul Fitri') !== false
            || stripos($summary, 'Natal') !== false;
    }

    /**
     * Cadangan perkiraan 1 Syawal (estimasi hisab) jika kalender V2 gagal
     * diambil atau belum memuat tahun tersebut. Sama dengan dasar prediksi THR.
     */
    private const PERKIRAAN_LEBARAN = [
        '2027-03-10',
        '2028-02-27',
        '2029-02-15',
        '2030-02-05',
    ];

    /**
     * Info Ramadan terdekat yang belum lewat (Lebaran >= hari ini).
     *
     * @return array|null ['puasa' => Carbon, 'lebaran' => Carbon, 'pasti' => bool]
     *                    null jika tidak ada data sama sekali.
     */
    public static function getInfoRamadan(\Carbon\Carbon $hariIni)
    {
        $hariIni = $hariIni->copy()->startOfDay();
        $libur = self::getHariLiburV2();
        ksort($libur);

        // Kumpulkan hari pertama Idul Fitri & 1 Ramadan per tahun dari V2.
        $lebaranPerTahun = [];
        $ramadanPerTahun = [];
        foreach ($libur as $tgl => $item) {
            if (!is_array($item) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) {
                continue;
            }
            $tahun = substr($tgl, 0, 4);
            $summary = $item['summary'][0] ?? '';
            if (stripos($summary, 'Hari Idul Fitri') === 0 && !isset($lebaranPerTahun[$tahun])) {
                $lebaranPerTahun[$tahun] = [
                    'tanggal' => $tgl,
                    'pasti'   => stripos($summary, 'belum pasti') === false,
                ];
            }
            if (stripos($summary, '1 Ramadan') === 0 && !isset($ramadanPerTahun[$tahun])) {
                $ramadanPerTahun[$tahun] = $tgl;
            }
        }

        foreach (self::PERKIRAAN_LEBARAN as $tgl) {
            $tahun = substr($tgl, 0, 4);
            if (!isset($lebaranPerTahun[$tahun])) {
                $lebaranPerTahun[$tahun] = ['tanggal' => $tgl, 'pasti' => false];
            }
        }
        ksort($lebaranPerTahun);

        foreach ($lebaranPerTahun as $tahun => $info) {
            $lebaran = \Carbon\Carbon::parse($info['tanggal'])->startOfDay();
            if ($lebaran->lt($hariIni)) {
                continue;
            }
            // Tanpa data 1 Ramadan, puasa diperkirakan 30 hari sebelum Lebaran.
            $puasa = isset($ramadanPerTahun[$tahun])
                ? \Carbon\Carbon::parse($ramadanPerTahun[$tahun])->startOfDay()
                : $lebaran->copy()->subDays(30);

            return ['puasa' => $puasa, 'lebaran' => $lebaran, 'pasti' => $info['pasti']];
        }

        return null;
    }

    /** Format tanggal Indonesia, contoh: 25 Mei 2025. */
    public static function formatTanggalIndo(\Carbon\Carbon $tanggal)
    {
        $bulan = [
            1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
            'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
        ];

        return $tanggal->day . ' ' . $bulan[$tanggal->month] . ' ' . $tanggal->year;
    }

    /**
     * Tanggal gajian bulan tertentu: tanggal 25, dimajukan ke hari kerja
     * sebelumnya jika tanggal 25 libur / cuti bersama Lebaran-Natal.
     */
    public static function tanggalGajian($tahun, $bulan)
    {
        $tanggal = \Carbon\Carbon::create($tahun, $bulan, 25)->startOfDay();
        // Batas 24 iterasi agar tidak pernah keluar dari bulan yang sama.
        for ($i = 0; $i < 24 && self::isLiburGajian($tanggal); $i++) {
            $tanggal->subDay();
        }

        return $tanggal;
    }

    public static function sendMessageHTML($data,$chatId)
    {
        $url = "https://api.telegram.org/bot" . env('TELEGRAM_BOT_TOKEN') . "/sendMessage"
            . "?disable_web_page_preview=true&chat_id=" . $chatId
            . "&text=" . urlencode($data['text']);
        if(isset($data['reply_to_message_id']))
            $url .= "&reply_to_message_id=" . $data['reply_to_message_id'];
        file_get_contents($url."&parse_mode=html");
    }

    public static function sendMessageHTMLPulang($data,$chatId)
    {
        $sendMessageUrl = 'https://api.telegram.org/bot' . env('TELEGRAM_BOT_TOKEN') . '/sendMessage';
        $html = file_get_contents(base_path()."/public/templateMauPulang.html");
        $parameters = array(
          'reply_to_message_id' => $data['reply_to_message_id'],
          'chat_id' => $chatId,
          'parse_mode' => 'HTML',
          'text' => $html
        );

        Log::info('----mauPulang----');
        Log::info('post: '.json_encode($parameters));
        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $sendMessageUrl);
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $parameters);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);

        $result = curl_exec($curl);
        curl_close($curl);
        Log::info('----mauPulang----');
    }

    public static function sendMessage($data,$chatId)
    {
        $url = "https://api.telegram.org/bot" . env('TELEGRAM_BOT_TOKEN') . "/sendMessage"
            . "?disable_web_page_preview=true&chat_id=" .$chatId
            . "&text=" . urlencode($data['text']);
        if(isset($data['reply_to_message_id']))
            $url .= "&reply_to_message_id=" . $data['reply_to_message_id'];
        file_get_contents($url."&parse_mode=html");
    }

    public static function sendPhoto($data,$chatId)
    {
        $url = "https://api.telegram.org/bot" . env('TELEGRAM_BOT_TOKEN') . "/sendPhoto"
            . "?chat_id=" . $chatId
            . "&photo=" . urlencode($data['photo']);
            if(isset($data['caption']))
                $url .= "&caption=" . $data['caption'];
            if(isset($data['parse_mode']))
                $url .= "&parse_mode=" . $data['parse_mode'];
            if(isset($data['reply_to_message_id']))
                $url .= "&reply_to_message_id=" . $data['reply_to_message_id'];
        file_get_contents($url);
    }

    public static function sendPhotoCurl($data,$chatId)
    {
        $bot_url    = "https://api.telegram.org/bot". env('TELEGRAM_BOT_TOKEN') . "/";
        $url        = $bot_url . "sendPhoto?chat_id=" . $chatId ;

        $post_fields = array('chat_id'   => env('TELEGRAM_CHAT_ID'),
            'photo'                   => $data['photo'],
            'reply_to_message_id'     => $data['reply_to_message_id'],
        );

        $ch = curl_init(); 
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            "Content-Type:multipart/form-data"
        ));
        curl_setopt($ch, CURLOPT_URL, $url); 
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1); 
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields); 
        $output = curl_exec($ch);
        $err = curl_error($ch);
    
        curl_close($ch);
    
        if ($err) {
            Log::info('----mauJadiGambar----');
            Log::info("cURL Error #:" . $err);
        }
    }

    public static function sendPhotoKutipan($data,$chatId)
    {
        $url = "https://api.telegram.org/bot" . env('TELEGRAM_BOT_TOKEN') . "/sendPhoto"
            . "?chat_id=" . $chatId
            . "&photo=" . $data['photo'];
            if(isset($data['reply_to_message_id']))
                $url .= "&reply_to_message_id=" . $data['reply_to_message_id'];
        file_get_contents($url);
    }

    public static function sendAnimation($data,$chatId)
    {
        // File lokal (mis. dari public/) diupload langsung via multipart
        if (is_file($data['animation'])) {
            $post = [
                'chat_id' => $chatId,
                'animation' => new \CURLFile($data['animation'], 'image/gif'),
            ];
            foreach (['caption', 'parse_mode', 'reply_to_message_id'] as $key) {
                if (isset($data[$key]))
                    $post[$key] = $data[$key];
            }
            $curl = curl_init("https://api.telegram.org/bot" . env('TELEGRAM_BOT_TOKEN') . "/sendAnimation");
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $post,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
            ]);
            curl_exec($curl);
            curl_close($curl);
            return;
        }

        $url = "https://api.telegram.org/bot" . env('TELEGRAM_BOT_TOKEN') . "/sendAnimation"
            . "?chat_id=" . $chatId
            . "&animation=" . urlencode($data['animation']);
            if(isset($data['caption']))
                $url .= "&caption=" . $data['caption'];
            if(isset($data['parse_mode']))
                $url .= "&parse_mode=" . $data['parse_mode'];
            if(isset($data['reply_to_message_id']))
                $url .= "&reply_to_message_id=" . $data['reply_to_message_id'];
        file_get_contents($url);
    }

    public static function getHargaCrypto()
    {
        $curl = curl_init();
        $agent = 'Mozilla/4.0 (compatible; MSIE 6.0; Windows NT 5.1; SV1)';
        curl_setopt_array($curl, array(
            CURLOPT_URL => "https://api.pintu.co.id/v2/trade/price-changes",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => "GET",
            CURLOPT_USERAGENT => $agent
        ));

    
        $response = curl_exec($curl);
        $err = curl_error($curl);
    
        curl_close($curl);
    
        if ($err) {
            echo "cURL Error #:" . $err;
        } else {
            return $response;
        }
    }

    public static function checkPositifNumber($number) {
        if($number>0)
            return "+".$number;
        else
            return $number;
    }

    public static function format_number($number) {
        return number_format($number, 0, ',', '.');
    }

    public static function cek_hari($hari) {
        switch($hari) {
            case 'Sun':
                $hari_ini = "Minggu";
            break;
    
            case 'Mon':			
                $hari_ini = "Senin";
            break;
    
            case 'Tue':
                $hari_ini = "Selasa";
            break;
    
            case 'Wed':
                $hari_ini = "Rabu";
            break;
    
            case 'Thu':
                $hari_ini = "Kamis";
            break;
    
            case 'Fri':
                $hari_ini = "Jumat";
            break;
    
            case 'Sat':
                $hari_ini = "Sabtu";
            break;
            
            default:
                $hari_ini = "Tidak di ketahui";		
            break;
        }
        return $hari_ini;
    }

    public static function get_cuaca($id) {
        $data = [
            "0" => "Cerah / Clear Sky",
            "1" => "Cerah Berawan / Partly Cloudy",
            "2" => "Cerah Berawan / Partly Cloudy",
            "3" => "Berawan / Mostly Cloudy",
            "4" => "Berawan Tebal / Overcast",
            "5" => "Udara Kabur / Haze",
            "10" => "Asap / Smoke",
            "45" => "Kabut / Fog",
            "60" => "Hujan Ringan / Light Rain",
            "61" => "Hujan Sedang / Rain",
            "63" => "Hujan Lebat / Heavy Rain",
            "80" => "Hujan Lokal / Isolated Shower",
            "95" => "Hujan Petir / Severe Thunderstorm",
            "97" => "Hujan Petir / Severe Thunderstorm"
        ];

        if(isset($data[$id]))
            return $data[$id];
        else
            return "Tidak di ketahui";
    }
    
    public static function isWeekend($date) {
        $weekDay = date('w', strtotime($date));
        return ($weekDay == 0 || $weekDay == 6);
    }

    public static function validateDate($date, $format = 'd/m/Y_H:i'){
        $d = \DateTime::createFromFormat($format, $date);
        return $d && $d->format($format) === $date;
    }

    public static function send($method, $data)
    {
        $url = "https://api.telegram.org/bot".env('TELEGRAM_BOT_TOKEN'). "/" . $method;

        if (!$curld = curl_init()) {
            exit;
        }
        Log::info('----mauTest----');
        Log::info('post: '.json_encode($data));
        Log::info('url: '.$url);
        curl_setopt($curld, CURLOPT_POST, true);
        curl_setopt($curld, CURLOPT_POSTFIELDS, $data);
        curl_setopt($curld, CURLOPT_URL, $url);
        curl_setopt($curld, CURLOPT_RETURNTRANSFER, true);
        $output = curl_exec($curld);
        curl_close($curld);
        Log::info('----mauTest----');
        return $output;
    }
}
