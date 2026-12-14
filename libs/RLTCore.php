<?php

// ===========================================================================
// RLTHub — gemeinsamer Kern für RLTHub (Modbus TCP), RLTHubGateway (Symcons
// natives ModBus-Gateway, RS485/RTU) und RLTHubDiscovery.
//
//   RLT_ModbusTcpClient / RLT_ModbusGatewayClient — Verbindungsfassade
//     (SUITE.md 9j), beide implementieren RLT_ModbusClientInterface.
//   RLT_VentilationDriverInterface — Vertrag jedes Hersteller-Treibers.
//   RLT_RobathermTrueControlDriver, RLT_ProxonFwtDriver, RLT_PichlerLgDriver — Treiber.
//   RLT_Drivers — Treiberliste (Bezeichnung, Transport, Hinweis).
//   RLT_HubTrait — gemeinsame Instanzlogik von RLTHub und RLTHubGateway,
//     implementiert den `Type=>'ventilation'`-Vertrag (SUITE.md, 1.0).
//
// Alle Registerkarten sind bewusst mit ihrer Herkunft und ihrem
// Verifikationsstand markiert (SUITE.md „Registerkarten: erst messen, dann
// glauben").
// ===========================================================================

require_once __DIR__ . '/RLT_Text.php';
require_once __DIR__ . '/RLTPanels.php';

interface RLT_ModbusClientInterface
{
    /** Function 3. Liefert 0-indiziertes Array der 16-Bit-Rohwerte oder null. */
    public function readHolding($startReg, $count);

    /** Function 4. */
    public function readInput($startReg, $count);

    /** Function 1. Liefert 0-indiziertes Array 0/1 oder null. */
    public function readCoils($startReg, $count);

    public function close(): void;
}

class RLT_ModbusTcpClient implements RLT_ModbusClientInterface
{
    public $host;
    public $port;
    public $unitId;

    /** @var resource|null offene Verbindung für die Dauer eines Zyklus */
    private $sock = null;
    private $tid = 0;
    /** 'connect' | 'write' | 'eof' | 'timeout' | 'frame' | '' */
    public $lastError = '';

    public function __construct($host, $port, $unitId)
    {
        $this->host   = $host;
        $this->port   = $port;
        $this->unitId = $unitId;
    }

    public function readHolding($startReg, $count)
    {
        return $this->modbusReadRegisters(0x03, $startReg, $count);
    }

    public function readInput($startReg, $count)
    {
        return $this->modbusReadRegisters(0x04, $startReg, $count);
    }

    public function readCoils($startReg, $count)
    {
        $pdu = $this->transact(pack('Cnn', 0x01, $startReg, $count));
        if ($pdu === null || strlen($pdu) < 2) {
            return null;
        }
        $rfc = ord($pdu[0]);
        if ($rfc & 0x80 || $rfc !== 0x01) {
            return null;
        }
        return RLT_Decode::unpackBits(substr($pdu, 2, ord($pdu[1])), $count);
    }

    public function close(): void
    {
        if ($this->sock) {
            @fclose($this->sock);
        }
        $this->sock = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    private function connect(): bool
    {
        if ($this->sock) {
            return true;
        }
        $s = @fsockopen($this->host, $this->port, $errno, $errstr, 3.0);
        if ($s === false) {
            $this->lastError = 'connect';
            return false;
        }
        stream_set_timeout($s, 3);
        $this->sock = $s;
        return true;
    }

    // Eine Verbindung je Lesezyklus, ein zweiter Versuch nur bei
    // weggebrochener, schon benutzter Verbindung — gleiche Begründung und
    // Logik wie MHUB_ModbusTcpClient (MeterHub).
    private function transact(string $pdu): ?string
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $reused = $this->sock !== null;
            if (!$this->connect()) {
                return null;
            }
            $resp = $this->exchange($pdu);
            if ($resp !== null) {
                $this->lastError = '';
                return $resp;
            }
            $this->close();
            if (!$reused || !in_array($this->lastError, ['write', 'eof'], true)) {
                return null;
            }
        }
        return null;
    }

    private function exchange(string $pdu): ?string
    {
        $this->tid = ($this->tid % 65535) + 1;
        $tid = $this->tid;
        $frame = pack('nnn', $tid, 0, strlen($pdu) + 1) . chr($this->unitId) . $pdu;
        if (@fwrite($this->sock, $frame) !== strlen($frame)) {
            $this->lastError = 'write';
            return null;
        }
        $deadline = microtime(true) + 3.0;
        while (true) {
            $head = $this->readExact(7, $deadline);
            if ($head === null) {
                return null;
            }
            $h = unpack('ntid/npid/nlen', $head);
            if ($h['len'] < 2 || $h['len'] > 260) {
                $this->lastError = 'frame';
                return null;
            }
            $body = $this->readExact($h['len'] - 1, $deadline);
            if ($body === null) {
                return null;
            }
            if ($h['tid'] === $tid) {
                return $body;
            }
            // Verspätete Antwort einer früheren Anfrage — verwerfen, weiterlesen.
        }
    }

    private function readExact(int $n, float $deadline): ?string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            if (microtime(true) >= $deadline) {
                $this->lastError = 'timeout';
                return null;
            }
            $chunk = @fread($this->sock, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = @stream_get_meta_data($this->sock);
                $this->lastError = !empty($meta['timed_out']) ? 'timeout' : 'eof';
                return null;
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    /**
     * Variablenprotokoll des Helios-Netzwerk-Gateways (Port 502, Unit-ID 180): ein Name „vXXXXX“ wird als
     * ASCII (NUL-terminiert, 16-Bit-Blöcke) ab Registeradresse 1 geschrieben, danach liefert das Lesen ab
     * Adresse 1 „vXXXXX=Wert“ + NUL. Das Schreiben dient NUR der Auswahl der zu lesenden Variable: es werden
     * ausschließlich reine Namen (^v\d{5}$, nie ein „=“) geschrieben, also nie ein Wert gesetzt.
     * Gibt den Wert hinter dem „=“ zurück oder null. Die Antwort muss mit dem angefragten Namen beginnen,
     * sonst zählt sie nicht (verspätete oder fremde Antwort).
     */
    public function readVariable(string $name, int $count): ?string
    {
        if (!preg_match('/^v\d{5}$/', $name)) {
            $this->lastError = 'frame';
            return null;
        }
        $count = max(4, min(100, $count));
        $req = $name . "\0";
        if (strlen($req) % 2 === 1) {
            $req .= "\0";
        }
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $ack = $this->transact(pack('Cnnc', 0x10, 1, intdiv(strlen($req), 2), strlen($req)) . $req);
            if ($ack === null || strlen($ack) < 5 || ord($ack[0]) !== 0x10) {
                if ($ack !== null) {
                    return null;
                }
                continue;
            }
            $regs = $this->modbusReadRegisters(0x03, 1, $count);
            if ($regs === null) {
                continue;
            }
            $text = '';
            foreach ($regs as $r) {
                $text .= chr(($r >> 8) & 0xFF) . chr($r & 0xFF);
            }
            $end = strpos($text, "\0");
            if ($end !== false) {
                $text = substr($text, 0, $end);
            }
            if (strpos($text, $name . '=') === 0) {
                return substr($text, strlen($name) + 1);
            }
        }
        return null;
    }

    private function modbusReadRegisters($fc, $startReg, $count)
    {
        $pdu = $this->transact(pack('Cnn', $fc, $startReg, $count));
        if ($pdu === null || strlen($pdu) < 2) {
            return null;
        }
        $rfc = ord($pdu[0]);
        if ($rfc & 0x80 || $rfc !== $fc) {
            return null;
        }
        $data = substr($pdu, 2, ord($pdu[1]));
        $regs = [];
        for ($i = 0; $i < $count && ($i * 2 + 1) < strlen($data); $i++) {
            $regs[$i] = (ord($data[$i * 2]) << 8) | ord($data[$i * 2 + 1]);
        }
        return $regs;
    }
}

// ===========================================================================
// RLT_ModbusGatewayClient — Verbindung über Symcons NATIVES ModBus-Gateway
// (RS485/Modbus RTU an einem seriellen Anschluss, z. B. USB-Dongle am
// Symcon-Host). Nutzlastformat gegen den Rohcode von Symcons Referenzmodul
// (symcon/SymconBC, EM24-DIN) verifiziert und von WPModbusHubGateway am
// 19.09.2026 an echter Hardware (Proxon T300) bestätigt: Anfrage
// {DataID {E310B701-...}, Function, Address, Quantity, Data ""}, Antwort roh:
// 2 Kopfbyte (Function + Bytezahl), danach 16-Bit-Register big-endian.
//
// Funktioniert NUR in einer Instanz, die ein ModBus-Gateway als Parent hat
// (Kind-Modul RLTHubGateway mit parentRequirements) — SendDataToParent()
// ohne Parent liefert nichts. Die Slave-ID sitzt am Gateway ("DeviceID").
// Coils sind hier nicht hardwarebestätigt (das Referenzmodul liest keine).
// ===========================================================================
class RLT_ModbusGatewayClient implements RLT_ModbusClientInterface
{
    public const GATEWAY_GUID = '{A5F663AB-C400-4FE5-B207-4D67CC030564}';
    public const DATA_ID = '{E310B701-4AE7-458E-B618-EC13A1A6F6A8}';
    // Nach so vielen Anfragen in Folge ohne jede Antwort werden die übrigen
    // Anfragen des Zyklus übersprungen — das Gateway wartet je Anfrage
    // (Standard 5 s), ein stummer Regler würde sonst den ganzen Zyklus blockieren.
    private const MAX_CONSECUTIVE_NO_REPLY = 2;

    /** @var callable string(string $json) — liefert die rohe Antwort oder false */
    private $sendFn;
    private $noReplyStreak = 0;
    public $lastError = '';

    public function __construct(callable $sendFn)
    {
        $this->sendFn = $sendFn;
    }

    public function readHolding($startReg, $count)
    {
        $data = $this->request(3, (int)$startReg, (int)$count);
        return $data === null ? null : RLT_Decode::unpackRegisters($data, (int)$count);
    }

    public function readInput($startReg, $count)
    {
        $data = $this->request(4, (int)$startReg, (int)$count);
        return $data === null ? null : RLT_Decode::unpackRegisters($data, (int)$count);
    }

    public function readCoils($startReg, $count)
    {
        $data = $this->request(1, (int)$startReg, (int)$count);
        return $data === null ? null : RLT_Decode::unpackBits($data, (int)$count);
    }

    public function close(): void
    {
    }

    /** Nutzdaten der Antwort (ohne die 2 Kopfbyte) oder null. */
    private function request(int $function, int $address, int $quantity): ?string
    {
        if ($this->noReplyStreak >= self::MAX_CONSECUTIVE_NO_REPLY) {
            $this->lastError = RLT_Text::t('skipped (controller not responding)');
            return null;
        }
        $json = json_encode([
            'DataID'   => self::DATA_ID,
            'Function' => $function,
            'Address'  => $address,
            'Quantity' => $quantity,
            'Data'     => '',
        ]);
        if ($json === false) {
            $this->lastError = RLT_Text::t('request could not be encoded');
            return null;
        }
        $resp = ($this->sendFn)($json);
        if (!is_string($resp) || strlen($resp) < 2) {
            $this->noReplyStreak++;
            $this->lastError = RLT_Text::t('no response');
            return null;
        }
        // Modbus-Exception (Function | 0x80): gültige Antwort, aber kein Wert.
        if ((ord($resp[0]) & 0x80) !== 0) {
            $this->noReplyStreak = 0;
            $this->lastError = RLT_Text::t('Modbus exception %d', ord($resp[1]));
            return null;
        }
        $this->noReplyStreak = 0;
        $this->lastError = '';
        return substr($resp, 2);
    }
}

class RLT_Ui
{
    /** Farbe der „automatisch übernommen“-Zeilen (SUITE.md 21.09.2026), Label-Eigenschaft `color`. */
    public const AUTO_GREEN = 0x2E8B3D;

    /** Grün für 🔗-Zeilen, sonst -1 (= Standardfarbe). */
    public static function color(string $caption): int
    {
        return strpos($caption, '🔗') === 0 ? self::AUTO_GREEN : -1;
    }

    /** Label-Element; die Farbe nur setzen, wenn sie vom Standard abweicht. */
    public static function line(string $name, string $caption): array
    {
        $el = ['type' => 'Label', 'name' => $name, 'caption' => $caption];
        if (self::color($caption) !== -1) {
            $el['color'] = self::color($caption);
        }
        return $el;
    }
}

class RLT_Decode
{
    /** Rohdaten (big-endian 16 Bit) -> 0-indiziertes Registerarray. */
    public static function unpackRegisters(string $data, int $count): array
    {
        $regs = [];
        for ($i = 0; $i < $count && ($i * 2 + 1) < strlen($data); $i++) {
            $regs[$i] = (ord($data[$i * 2]) << 8) | ord($data[$i * 2 + 1]);
        }
        return $regs;
    }

    /** Bitgepackte Coil-Antwort (LSB = erster Coil) -> 0-indiziertes 0/1-Array. */
    public static function unpackBits(string $data, int $count): array
    {
        $bits = [];
        for ($i = 0; $i < $count; $i++) {
            $byteIdx = intdiv($i, 8);
            if ($byteIdx >= strlen($data)) {
                break;
            }
            $bits[$i] = (ord($data[$byteIdx]) >> ($i % 8)) & 1;
        }
        return $bits;
    }

    /** Rohregister (0..65535) -> signed 16 Bit. */
    public static function int16(int $raw): int
    {
        $v = $raw & 0xFFFF;
        return $v > 32767 ? $v - 65536 : $v;
    }

    /**
     * WRG-Wirkungsgrad in % aus Außen-/Zu-/Ablufttemperatur:
     * η = (Zuluft − Außenluft) / (Abluft − Außenluft), auf 0..100 begrenzt.
     * Bei kleinem Abstand Abluft/Außenluft numerisch instabil → 0.
     */
    public static function heatRecoveryEfficiency(float $outside, float $supply, float $extract): float
    {
        $denom = $extract - $outside;
        if (abs($denom) <= 0.5) {
            return 0.0;
        }
        return max(0.0, min(100.0, (($supply - $outside) / $denom) * 100.0));
    }
}

// ---------------------------------------------------------------------------
// RLT_VentilationDriverInterface — Vertrag jedes Hersteller-Treibers. Die
// Idents von getBaseVars() entsprechen dem mit EMS abgestimmten
// `Type=>'ventilation'`-Feldregister (SUITE.md); was die Datenquelle nicht
// hergibt, registriert der Treiber gar nicht (Vertragsfeld dann 0).
// ---------------------------------------------------------------------------
interface RLT_VentilationDriverInterface
{
    /** [ident, caption, type(F/I/B), profile, archive] je Basisvariable. */
    public function getBaseVars(): array;

    /** Liest einen Zyklus, schreibt über $hub->SetVar*(). Rückgabe: alle Pflichtwerte gelesen? */
    public function readValues($mb, $hub): bool;

    /** Zählt die Doku-Adresse ab 1 (Wire = Doku − 1)? Vorgabe des Treibers für AddressBase „automatisch". */
    public function addressOneBasedDefault(): bool;

    /** Für die Suche: null = nicht erkannt, sonst Kurzbeschreibung des Fundes. Rein lesend. */
    public function probe($mb): ?string;

    /** Hinweistexte für das Doku-Panel (Herkunft, Annahmen, Verifikationsstand). */
    public function getNotes(): array;
}

// ===========================================================================
// RLT_RobathermTrueControlDriver — Robatherm TrueControl DDC (Modbus TCP).
//
// ⚠️ Registeradressen stammen aus EINER konkreten Modbusdatenpunktliste
// (Auftragsnummer 102751.1, TrueControl Version 1.25, Januar 2019).
// TrueControl-DDCs werden je Projekt individuell parametriert — das ist KEIN
// fixer Firmware-Standard. ⚠️ Temperaturen: Faktor 10 angenommen (Liste
// nennt nur „INT"). ⚠️ Adress-Basis: Liste zählt ab 1 (Modicon), ob auf der
// Leitung ebenfalls, ist unbestätigt → Formularschalter AddressBase.
// Betriebsstunden-„Faktor"-Register (Bedeutung unerklärt) bleiben außen vor.
// ===========================================================================
class RLT_RobathermTrueControlDriver implements RLT_VentilationDriverInterface
{
    private const REG_OUTSIDE_TEMP   = 2001;
    private const REG_SUPPLY_TEMP    = 2019;
    private const REG_EXTRACT_TEMP   = 2049;
    private const REG_CO_PPM         = 2061;
    private const REG_FILTER1_HOURS  = 2737;
    private const REG_FAN1_FLOW      = 2352;
    private const REG_FAN2_FLOW      = 2354;
    private const REG_SYSTEM_SWITCH  = 1993;
    private const COIL_FAULT_SUMMARY = 6;
    private const COIL_WATCHDOG      = 1;

    public function addressOneBasedDefault(): bool
    {
        return true;
    }

    public function getBaseVars(): array
    {
        return [
            ['outsideTemp',            'Outdoor air temperature',         'F', 'NRG.Celsius', true],
            ['supplyTemp',             'Supply air temperature',          'F', 'NRG.Celsius', true],
            ['extractTemp',            'Extract air temperature',         'F', 'NRG.Celsius', true],
            ['co2',                    'Air quality (CO)',                'F', 'RLT.Ppm',     true],
            ['heatRecoveryEfficiency', 'Heat recovery efficiency (calculated)', 'F', 'NRG.Percent', true],
            ['filterRuntimeHours',     'Operating hours, filter 1',       'F', 'RLT.Hours',   true],
            ['fan1Flow',               'Fan 1 air flow',                  'F', 'NRG.Percent', true],
            ['fan2Flow',               'Fan 2 air flow',                  'F', 'NRG.Percent', true],
            ['faultSummary',           'Collective fault',                   'B', '~Alert',      false],
            ['systemSwitch',           'System switch',                   'B', '',            false],
            ['watchdogOk',             'TrueControl watchdog acknowledged (diagnostics)', 'B', '',  false],
        ];
    }

    public function getNotes(): array
    {
        return [
            'Robatherm TrueControl: register addresses from ONE specific system configuration (order number 102751.1). TrueControl is parameterized individually per project — addresses may differ on other systems. Check against your own Modbus data point list before using it in production.',
            'Temperatures: raw register value ÷ 10 = °C (a common assumption, not documented by the manufacturer for this device; unverified). Air quality (CO) and the fan air flow factor are passed through as raw values.',
            'Address base: the list counts from 1. Whether the wire counts from 1 as well is unconfirmed — with "automatic" the documented address is reduced by 1; on zero values or errors switch to "documented address = wire address".',
            'The heat recovery efficiency is calculated from the outdoor, supply and extract air temperature, not delivered by the device.',
        ];
    }

    public function probe($mb): ?string
    {
        $t = $this->readTemps($mb, new RLT_ProbeAddress(true));
        if ($t === null) {
            return null;
        }
        return RLT_Text::t('Outdoor air %s °C, supply air %s °C, extract air %s °C', RLT_Text::number($t[0]), RLT_Text::number($t[1]), RLT_Text::number($t[2]));
    }

    /** @return array{0:float,1:float,2:float}|null plausible Temperaturen oder null */
    private function readTemps($mb, $addr): ?array
    {
        $raw = [
            $mb->readHolding($addr->wire(self::REG_OUTSIDE_TEMP), 1),
            $mb->readHolding($addr->wire(self::REG_SUPPLY_TEMP), 1),
            $mb->readHolding($addr->wire(self::REG_EXTRACT_TEMP), 1),
        ];
        $t = [];
        foreach ($raw as $r) {
            if ($r === null || !isset($r[0])) {
                return null;
            }
            $v = RLT_Decode::int16($r[0]) / 10.0;
            if ($v < -50.0 || $v > 70.0) {
                return null;
            }
            $t[] = $v;
        }
        // Ein Gerät, das überall 0 liefert, ist kein Fund.
        if ($t[0] == $t[1] && $t[1] == $t[2]) {
            return null;
        }
        return $t;
    }

    public function readValues($mb, $hub): bool
    {
        $ok = true;

        $outsideRaw = $mb->readHolding($hub->WireAddress(self::REG_OUTSIDE_TEMP), 1);
        $supplyRaw  = $mb->readHolding($hub->WireAddress(self::REG_SUPPLY_TEMP), 1);
        $extractRaw = $mb->readHolding($hub->WireAddress(self::REG_EXTRACT_TEMP), 1);

        $outside = $outsideRaw !== null ? RLT_Decode::int16($outsideRaw[0]) / 10.0 : null;
        $supply  = $supplyRaw  !== null ? RLT_Decode::int16($supplyRaw[0]) / 10.0  : null;
        $extract = $extractRaw !== null ? RLT_Decode::int16($extractRaw[0]) / 10.0 : null;

        foreach (['outsideTemp' => $outside, 'supplyTemp' => $supply, 'extractTemp' => $extract] as $ident => $v) {
            if ($v !== null) {
                $hub->SetVarFloat($ident, $v);
            } else {
                $ok = false;
            }
        }
        if ($outside !== null && $supply !== null && $extract !== null) {
            $hub->SetVarFloat('heatRecoveryEfficiency', RLT_Decode::heatRecoveryEfficiency($outside, $supply, $extract));
        }

        $rawFloats = [
            'co2'                => self::REG_CO_PPM,
            'filterRuntimeHours' => self::REG_FILTER1_HOURS,
            'fan1Flow'           => self::REG_FAN1_FLOW,
            'fan2Flow'           => self::REG_FAN2_FLOW,
        ];
        foreach ($rawFloats as $ident => $reg) {
            $r = $mb->readHolding($hub->WireAddress($reg), 1);
            if ($r !== null) {
                $hub->SetVarFloat($ident, (float)RLT_Decode::int16($r[0]));
            } else {
                $ok = false;
            }
        }

        // Anlagenschalter und Watchdog sind rein informativ (v0.x ist
        // Monitoring-only) — Fehler lassen $ok unangetastet.
        $sys = $mb->readHolding($hub->WireAddress(self::REG_SYSTEM_SWITCH), 1);
        if ($sys !== null) {
            $hub->SetVarBoolean('systemSwitch', RLT_Decode::int16($sys[0]) !== 0);
        }

        $fault = $mb->readCoils($hub->WireAddress(self::COIL_FAULT_SUMMARY), 1);
        if ($fault !== null) {
            $hub->SetVarBoolean('faultSummary', (bool)($fault[0] ?? 0));
        } else {
            $ok = false;
        }

        $wd = $mb->readCoils($hub->WireAddress(self::COIL_WATCHDOG), 1);
        if ($wd !== null) {
            $hub->SetVarBoolean('watchdogOk', (bool)($wd[0] ?? 0));
        }

        return $ok;
    }
}

/** Adressumrechnung für die Suche (kein Hub vorhanden). */
class RLT_ProbeAddress
{
    private $oneBased;

    public function __construct(bool $oneBased)
    {
        $this->oneBased = $oneBased;
    }

    public function wire(int $documented): int
    {
        return $this->oneBased ? $documented - 1 : $documented;
    }
}

// ===========================================================================
// RLT_ProxonFwtDriver — Proxon FWT 2.0 (Zimmermann), Zu-/Abluft-Wärmepumpe
// mit Lüftungsfunktion. NUR Modbus RTU (RS485), Werks-Slave-ID 41, 19200
// Baud, 8E1 — also über RLTHubGateway (Symcons ModBus-Gateway).
//
// Quelle: „Modbus Liste FWT2.0 ver2" (Zimmermann-Kundendoku, nicht
// öffentlich, nicht Teil dieses Repos — hier nur die benutzten Adressen).
// Input-Register (Function 4): T1 Zuluft 195, T7 Abluft 196, T3 Frischluft
// 198, Störung 47. Holding-Register (Function 3): Betriebsart 16 (0 = Aus),
// Stunden Gerätefilter 469.
//
// Verifikation (21.09.2026, an einer echten FWT über das ModBus-Gateway, je Rohwert
// gegen das Display): Adressen und Function Codes stimmen, Adress-Basis =
// Excel-Nummer = Wire-Adresse, Temperaturen = Roh/100 (T3 1420 = 14,2 °C,
// T1 1825 = 18,25 °C, T7 2420 = 24,2 °C), Störung 0 = keine Störung,
// Filterstunden 469 = 1069 h, Betriebsart 16 = 1 (EcoSommer).
// ⚠️ Weiter offen: Temperaturen unter 0 °C. Die Liste nennt „uint16, *100" ohne
// Offset, Winterwerte sind damit nicht darstellbar (die T300 nutzt
// °C = Roh/10 − 100). Bis ein Roh-/Display-Paar bei Minusgraden vorliegt,
// bleibt „Wert ≥ 32768 = negativ (Zweierkomplement)" eine Annahme.
// ⚠️ „Störung" (Register 47) ist ein Zahlenwert: 0 = keine Störung ist bestätigt;
// jeder Wert ≠ 0 gilt als Störung, die Bedeutung der Codes ist nicht dokumentiert.
// ===========================================================================
class RLT_ProxonFwtDriver implements RLT_VentilationDriverInterface
{
    private const IN_FAULT       = 47;
    private const IN_T1_SUPPLY   = 195;
    private const IN_T7_EXTRACT  = 196;
    private const IN_T3_OUTSIDE  = 198;
    private const HR_MODE        = 16;
    private const HR_FILTER_HRS  = 469;

    public function addressOneBasedDefault(): bool
    {
        return false;
    }

    public function getBaseVars(): array
    {
        return [
            ['outsideTemp',            'Fresh air temperature (T3)',      'F', 'NRG.Celsius', true],
            ['supplyTemp',             'Supply air temperature (T1)',     'F', 'NRG.Celsius', true],
            ['extractTemp',            'Extract air temperature (T7)',    'F', 'NRG.Celsius', true],
            ['heatRecoveryEfficiency', 'Heat recovery efficiency (calculated)', 'F', 'NRG.Percent', true],
            ['filterRuntimeHours',     'Operating hours, unit filter',    'F', 'RLT.Hours',   true],
            ['faultSummary',           'Fault',                           'B', '~Alert',      false],
            ['systemSwitch',           'Operating mode is not "Off"',    'B', '',            false],
        ];
    }

    public function getNotes(): array
    {
        return [
            'Proxon FWT 2.0 (Zimmermann): Modbus RTU over RS485 only (factory slave ID 41, 19200 baud, 8E1) — via Symcon\'s ModBus gateway. The register list is non-public customer documentation; only the addresses used here are stored.',
            'Checked on 21 September 2026 on a real FWT (raw value against the display): addresses, function codes, temperatures (raw value ÷ 100), fault 0 = no fault, filter hours and operating mode are correct. The number in the Excel list is used directly as the wire address.',
            'Still open: temperatures below 0 °C. The list gives no offset (the sister model T300 uses a bias). Until a raw/display value pair recorded below 0 °C is available, values of 32768 and above are interpreted as negative — this is an assumption.',
            'Fault: it is confirmed that 0 means no fault. Any other value in the "Stoerung" register counts as a collective fault; the meaning of the codes is not documented. The FWT does not provide fan air flow or air quality (the corresponding contract fields stay empty).',
        ];
    }

    public function probe($mb): ?string
    {
        $vals = [];
        foreach ([self::IN_T3_OUTSIDE, self::IN_T1_SUPPLY, self::IN_T7_EXTRACT] as $reg) {
            $r = $mb->readInput($reg, 1);
            if ($r === null || !isset($r[0])) {
                return null;
            }
            $v = self::regToTemp($r[0]);
            if ($v < -50.0 || $v > 80.0) {
                return null;
            }
            $vals[] = $v;
        }
        if ($vals[0] == $vals[1] && $vals[1] == $vals[2]) {
            return null;
        }
        return RLT_Text::t('Fresh air %s °C, supply air %s °C, extract air %s °C', RLT_Text::number($vals[0]), RLT_Text::number($vals[1]), RLT_Text::number($vals[2]));
    }

    public function readValues($mb, $hub): bool
    {
        $ok = true;
        $t = [];
        foreach (['outsideTemp' => self::IN_T3_OUTSIDE, 'supplyTemp' => self::IN_T1_SUPPLY, 'extractTemp' => self::IN_T7_EXTRACT] as $ident => $reg) {
            $r = $mb->readInput($hub->WireAddress($reg), 1);
            if ($r !== null && isset($r[0])) {
                $t[$ident] = self::regToTemp($r[0]);
                $hub->SetVarFloat($ident, $t[$ident]);
            } else {
                $ok = false;
            }
        }
        if (count($t) === 3) {
            $hub->SetVarFloat('heatRecoveryEfficiency', RLT_Decode::heatRecoveryEfficiency($t['outsideTemp'], $t['supplyTemp'], $t['extractTemp']));
        }

        $filter = $mb->readHolding($hub->WireAddress(self::HR_FILTER_HRS), 1);
        if ($filter !== null && isset($filter[0])) {
            $hub->SetVarFloat('filterRuntimeHours', (float)($filter[0] & 0xFFFF));
        } else {
            $ok = false;
        }

        $fault = $mb->readInput($hub->WireAddress(self::IN_FAULT), 1);
        if ($fault !== null && isset($fault[0])) {
            $hub->SetVarBoolean('faultSummary', RLT_Decode::int16($fault[0]) !== 0);
        } else {
            $ok = false;
        }

        // Betriebsart ist rein informativ — Fehler lässt $ok unangetastet.
        $mode = $mb->readHolding($hub->WireAddress(self::HR_MODE), 1);
        if ($mode !== null && isset($mode[0])) {
            $hub->SetVarBoolean('systemSwitch', ($mode[0] & 0xFFFF) !== 0);
        }

        return $ok;
    }

    /** uint16 „*100"; Werte ab 32768 als negativ (Zweierkomplement) — Annahme, siehe Klassenkopf. */
    private static function regToTemp(int $raw): float
    {
        return RLT_Decode::int16($raw) / 100.0;
    }
}

// ===========================================================================
// RLT_PichlerLgDriver — Pichler LG-Serie mit ES2020-Steuerung (LG 350/450/740/
// 1000), Modbus RTU (Werk: 19200 Baud, Parität gerade, Adresse 20) und ab
// Firmware 1.6 auch Modbus TCP (dort am Gerät einzuschalten).
//
// Quelle: „Modbus-Liste ES2020, Firmware v2.1.0" von pichlerluft.de (öffentlich
// verlinkt). Alle Werte Input-Register (Function 4), 16 Bit ohne Vorzeichen.
// Temperaturen: °C = (Rohwert + Offset) / 10^Dezimalstellen = (Rohwert − 1000) / 10
// (Bereich −30 … 130 °C), also anders als die FWT auch unter 0 °C definiert.
//
// ⚠️ Noch an KEINER Anlage geprüft. Ungeprüft sind insbesondere die Adress-Basis
// (die Liste nennt Adressen, sagt aber nicht, ob es Adressen am Gateway sind;
// Vorgabe hier: Listennummer = Adresse am Gateway) und die Zuordnung der
// Vertragsfelder.
//
// Bewusste Zuordnungen (mit Dietmar 21.09.2026 abgestimmt):
//  - Filter: Register 50 ist die RESTZEIT bis zur Filterwechselmeldung (h), keine
//    Betriebsstunden. `filterRuntimeHoursID` bleibt deshalb leer; Restzeit und
//    Filtermeldung (Register 41) sind eigene Variablen ohne Vertragsfeld.
//  - Volumenstrom: Zu-/Abluft-Istwert in m³/h (Register 46/47) auf
//    fan1Flow/fan2Flow, die Einheit steht im Variablenprofil (Robatherm liefert
//    dort einen Faktor in %).
//  - CO2 fehlt vorerst: die Register (89, 44, 5212) gibt es, ob ein Sensor
//    angeschlossen ist, weiß das Modul nicht — sonst stünde eine falsche 0 ppm da.
// ===========================================================================
class RLT_PichlerLgDriver implements RLT_VentilationDriverInterface
{
    private const IN_MODEL            = 25;  // LG_Modell (0 = LG350, 1 = LG450, 2 = LG740)
    private const IN_FAULT_SUMMARY    = 29;  // Relais_H12A Summenstörmeldung (0/1)
    private const IN_TEMPS            = 30;  // 30..33: T1 Außen, T2 Fortluft, T3 Abluft, T4 Zuluft
    private const IN_FILTER_ALARM     = 41;  // Relais_H12B Filtermeldung (0/1)
    private const IN_FLOW_SUPPLY      = 46;  // 46/47: Zuluft-/Abluft-Volumenstrom Istwert (m³/h)
    private const IN_STATUS           = 48;  // Betriebsstatus (0 Start, 1 Standby, 2 Anlauf, 3 Betrieb, 4 Nachlauf, 5 Standby Powersafe, 6 Test)
    private const IN_FILTER_REMAINING = 50;  // Restzeit bis Filterwechselmeldung (h)
    private const TEMP_OFFSET         = -1000;
    private const MODELS              = [0 => 'LG 350', 1 => 'LG 450', 2 => 'LG 740'];

    public function addressOneBasedDefault(): bool
    {
        return false;
    }

    public function getBaseVars(): array
    {
        return [
            ['outsideTemp',            'Outdoor air temperature (T1)',    'F', 'NRG.Celsius', true],
            ['supplyTemp',             'Supply air temperature (T4)',     'F', 'NRG.Celsius', true],
            ['extractTemp',            'Extract air temperature (T3)',    'F', 'NRG.Celsius', true],
            ['heatRecoveryEfficiency', 'Heat recovery efficiency (calculated)', 'F', 'NRG.Percent', true],
            ['fan1Flow',               'Supply air flow',                 'F', 'RLT.Flow',    true],
            ['fan2Flow',               'Extract air flow',                'F', 'RLT.Flow',    true],
            ['faultSummary',           'Collective fault signal',         'B', '~Alert',      false],
            ['filterAlarm',            'Filter alarm',                    'B', '~Alert',      false],
            ['filterHoursRemaining',   'Time remaining until filter change', 'F', 'RLT.Hours', false],
            ['systemSwitch',           'System in operation',             'B', '',            false],
        ];
    }

    public function getNotes(): array
    {
        return [
            'Pichler LG series with ES2020 controller (e.g. LG 350): register list from the manufacturer (Modbus list ES2020, firmware v2.1.0), not yet checked on any system. Modbus RTU (factory setting: 19200 baud, even parity, slave address 20) via RLTHubGateway; Modbus TCP from firmware 1.6 via RLTHub — Modbus TCP must first be enabled on the device.',
            'Temperatures: °C = (raw value − 1000) ÷ 10 according to the list, so values below 0 °C can be shown as well. The address base is unchecked: the list gives addresses but does not say whether they are wire addresses. Default: list number = wire address; on zero values or errors try the other choice under "Use a custom address base instead".',
            'Filter: the list provides the time remaining until the filter change alarm, not operating hours. The contract field "Operating hours, filter" therefore stays empty; remaining time and filter alarm are available as separate variables.',
            'Air flow: actual supply and extract air flow in m³/h (for Robatherm, a factor in %) — the unit is defined by the variable profile. Air quality (CO2) is missing for now: the registers exist, but it cannot be detected whether a sensor is connected.',
            'The heat recovery efficiency is calculated from the outdoor, supply and extract air temperature. A preheater coil can raise the supply air temperature and make the value appear too high.',
        ];
    }

    private static function regToTemp(int $raw): float
    {
        return (($raw & 0xFFFF) + self::TEMP_OFFSET) / 10.0;
    }

    public function probe($mb): ?string
    {
        $addr = new RLT_ProbeAddress(false);
        $model = $mb->readInput($addr->wire(self::IN_MODEL), 1);
        if ($model === null || !isset($model[0]) || !isset(self::MODELS[$model[0]])) {
            return null;
        }
        $t = $mb->readInput($addr->wire(self::IN_TEMPS), 4);
        if ($t === null || count($t) < 4) {
            return null;
        }
        $out = self::regToTemp($t[0]);
        $ext = self::regToTemp($t[2]);
        $sup = self::regToTemp($t[3]);
        foreach ([$out, $ext, $sup] as $v) {
            if ($v < -40.0 || $v > 80.0) {
                return null;
            }
        }
        return RLT_Text::t('%s: outdoor air %s °C, supply air %s °C, extract air %s °C', self::MODELS[$model[0]], RLT_Text::number($out), RLT_Text::number($sup), RLT_Text::number($ext));
    }

    public function readValues($mb, $hub): bool
    {
        $ok = true;

        $t = $mb->readInput($hub->WireAddress(self::IN_TEMPS), 4);
        if ($t !== null && count($t) >= 4) {
            $outside = self::regToTemp($t[0]);
            $extract = self::regToTemp($t[2]);
            $supply  = self::regToTemp($t[3]);
            $hub->SetVarFloat('outsideTemp', $outside);
            $hub->SetVarFloat('extractTemp', $extract);
            $hub->SetVarFloat('supplyTemp', $supply);
            $hub->SetVarFloat('heatRecoveryEfficiency', RLT_Decode::heatRecoveryEfficiency($outside, $supply, $extract));
        } else {
            $ok = false;
        }

        $fault = $mb->readInput($hub->WireAddress(self::IN_FAULT_SUMMARY), 1);
        if ($fault !== null && isset($fault[0])) {
            $hub->SetVarBoolean('faultSummary', ($fault[0] & 0xFFFF) !== 0);
        } else {
            $ok = false;
        }

        // Alles Weitere ist Zusatz: Fehlt es (z. B. ältere Firmware), bleibt der Zyklus gültig.
        $flow = $mb->readInput($hub->WireAddress(self::IN_FLOW_SUPPLY), 2);
        if ($flow !== null && count($flow) >= 2) {
            $hub->SetVarFloat('fan1Flow', (float)($flow[0] & 0xFFFF));
            $hub->SetVarFloat('fan2Flow', (float)($flow[1] & 0xFFFF));
        }
        $alarm = $mb->readInput($hub->WireAddress(self::IN_FILTER_ALARM), 1);
        if ($alarm !== null && isset($alarm[0])) {
            $hub->SetVarBoolean('filterAlarm', ($alarm[0] & 0xFFFF) !== 0);
        }
        $remaining = $mb->readInput($hub->WireAddress(self::IN_FILTER_REMAINING), 1);
        if ($remaining !== null && isset($remaining[0])) {
            $hub->SetVarFloat('filterHoursRemaining', (float)($remaining[0] & 0xFFFF));
        }
        $status = $mb->readInput($hub->WireAddress(self::IN_STATUS), 1);
        if ($status !== null && isset($status[0])) {
            // 2 = Anlauf, 3 = Betrieb, 4 = Nachlauf gelten als „in Betrieb“.
            $hub->SetVarBoolean('systemSwitch', in_array($status[0] & 0xFFFF, [2, 3, 4], true));
        }

        return $ok;
    }
}

// ===========================================================================
// RLT_HeliosEasyControlsDriver — Helios KWL easyControls 3.0, Modbus RTU
// (RS485, Werk laut Quelle: Adresse 1, 19200 Baud, Parität gerade, 1 Stoppbit).
//
// Quelle: Transkription der Registertabelle des Helios-Dokuments „Modbus RTU
// Functional and Interface Description", Nr. 25 483-001/-/V01/0521, auf
// taphome.com (Drittquelle; das Herstellerdokument selbst lag nicht vor).
// Alle Register sind Holding-Register (Function 3), 16 Bit ohne Vorzeichen.
// Temperaturen in Centi-Kelvin: °C = Rohwert / 100 − 273,15 (Messbereich laut
// Quelle 21000 … 33224).
//
// ⚠️ Noch an KEINEM Gerät geprüft, auch nicht gegen das Herstellerdokument.
// Ungeprüft: Adress-Basis (die Quelle nennt Dezimaladressen ohne Hinweis, ob
// es Adressen am Gateway sind; Vorgabe hier: Listennummer = Adresse am Gateway)
// und ob dieselbe Tabelle auch über Modbus TCP gilt (das Netzwerk-Gateway von
// Helios, Port 502/Adresse 180, arbeitet laut Herstellerdokument mit Variablen
// statt Registeradressen und ist hier NICHT abgedeckt).
//
// Bewusste Lücken (die Quelle kennt dazu keine Register): Störung und Filter
// (Warnung/Restzeit) → faultSummaryID/filterWarningID bleiben leer. CO2 und
// Feuchte (0 = „kein Sensor“) sind nicht abgebildet, sonst stünde eine falsche
// 0 ppm da. Die Lüfterdrehzahl in % geht auf fan1Flow (Einheit „%“), ist aber
// eine Drehzahl und kein Volumenstrom in m³/h.
// ===========================================================================
class RLT_HeliosEasyControlsDriver implements RLT_VentilationDriverInterface
{
    private const HR_FAN_SPEED    = 4353;  // aktuelle Lüfterdrehzahl 0–100 %
    private const HR_TEMPS        = 4354;  // 4354 Abluft, 4355 Fortluft, 4356 Außenluft
    private const HR_TEMP_SUPPLY  = 4358;  // Zuluft
    private const HR_STATE        = 4609;  // 0 = Home, 1 = Away
    private const HR_CELL_STATE   = 4616;  // 0 WRG, 1 Kühlrückgewinnung, 2 Bypass, 3 Abtauen
    private const CK_MIN          = 21000;
    private const CK_MAX          = 33224;

    public function addressOneBasedDefault(): bool
    {
        return false;
    }

    public function getBaseVars(): array
    {
        return [
            ['outsideTemp',            'Outdoor air temperature',          'F', 'NRG.Celsius', true],
            ['supplyTemp',             'Supply air temperature',           'F', 'NRG.Celsius', true],
            ['extractTemp',            'Extract air temperature',          'F', 'NRG.Celsius', true],
            ['exhaustTemp',            'Exhaust air temperature',          'F', 'NRG.Celsius', true],
            ['heatRecoveryEfficiency', 'Heat recovery efficiency (calculated)', 'F', 'NRG.Percent', true],
            ['fan1Flow',               'Fan speed',                        'F', 'NRG.Percent', true],
            ['awayMode',               'Away profile active',              'B', '',            false],
            ['bypassOpen',             'Bypass open',                      'B', '',            false],
            ['defrost',                'Defrost active',                   'B', '',            false],
        ];
    }

    public function getNotes(): array
    {
        return [
            'Helios KWL easyControls 3.0: register list from a third-party transcription (TapHome) of the Helios document "Modbus RTU Functional and Interface Description" (25 483-001, V01/0521), not checked against the manufacturer document or on any device. Modbus RTU over RS485 (factory setting according to that source: slave address 1, 19200 baud, even parity, 1 stop bit) via RLTHubGateway; all registers are holding registers (function 3).',
            'Temperatures: raw value in centi-Kelvin, °C = raw ÷ 100 − 273.15; values outside the sensor range 21000 … 33224 are ignored. The address base is unchecked: the source gives decimal addresses without saying whether they are wire addresses. Default: list number = wire address; on zero values or errors try the other choice under "Use a custom address base instead".',
            'Fan speed: the unit reports the current fan speed in % (0–100). It is passed on to the contract field "fan flow" with the unit %, but it is a speed, not an air flow in m³/h.',
            'The Home/Away profile, the bypass and the defrost state are available as separate variables. The source documents no fault register and no filter status, so the contract fields fault and filter stay empty. CO2 and humidity are not mapped (0 means "no sensor" in the source).',
            'The Helios network gateway (Modbus TCP, port 502, unit ID 180) works with variable names instead of register addresses and is not covered by this device type.',
        ];
    }

    /** Centi-Kelvin → °C; null = außerhalb des Messbereichs (kein Sensor/Fehler). */
    private static function ckToCelsius(int $raw): ?float
    {
        $raw &= 0xFFFF;
        if ($raw < self::CK_MIN || $raw > self::CK_MAX) {
            return null;
        }
        return $raw / 100.0 - 273.15;
    }

    public function probe($mb): ?string
    {
        $addr = new RLT_ProbeAddress(false);
        $t = $mb->readHolding($addr->wire(self::HR_TEMPS), 3);
        $s = $mb->readHolding($addr->wire(self::HR_TEMP_SUPPLY), 1);
        if ($t === null || count($t) < 3 || $s === null || !isset($s[0])) {
            return null;
        }
        $extract = self::ckToCelsius($t[0]);
        $outside = self::ckToCelsius($t[2]);
        $supply  = self::ckToCelsius($s[0]);
        if ($extract === null || $outside === null || $supply === null) {
            return null;
        }
        if ($extract == $outside && $outside == $supply) {
            return null;
        }
        return RLT_Text::t('Outdoor air %s °C, supply air %s °C, extract air %s °C', RLT_Text::number($outside), RLT_Text::number($supply), RLT_Text::number($extract));
    }

    public function readValues($mb, $hub): bool
    {
        $ok = true;
        $temps = [];

        $t = $mb->readHolding($hub->WireAddress(self::HR_TEMPS), 3);
        if ($t !== null && count($t) >= 3) {
            foreach (['extractTemp' => $t[0], 'exhaustTemp' => $t[1], 'outsideTemp' => $t[2]] as $ident => $raw) {
                $c = self::ckToCelsius($raw);
                if ($c !== null) {
                    $temps[$ident] = $c;
                    $hub->SetVarFloat($ident, $c);
                }
            }
        } else {
            $ok = false;
        }
        $s = $mb->readHolding($hub->WireAddress(self::HR_TEMP_SUPPLY), 1);
        if ($s !== null && isset($s[0])) {
            $c = self::ckToCelsius($s[0]);
            if ($c !== null) {
                $temps['supplyTemp'] = $c;
                $hub->SetVarFloat('supplyTemp', $c);
            }
        } else {
            $ok = false;
        }
        if (isset($temps['outsideTemp'], $temps['supplyTemp'], $temps['extractTemp'])) {
            $hub->SetVarFloat('heatRecoveryEfficiency', RLT_Decode::heatRecoveryEfficiency($temps['outsideTemp'], $temps['supplyTemp'], $temps['extractTemp']));
        }

        // Alles Weitere ist Zusatz: Fehlt es, bleibt der Zyklus gültig.
        $fan = $mb->readHolding($hub->WireAddress(self::HR_FAN_SPEED), 1);
        if ($fan !== null && isset($fan[0]) && ($fan[0] & 0xFFFF) <= 100) {
            $hub->SetVarFloat('fan1Flow', (float)($fan[0] & 0xFFFF));
        }
        $state = $mb->readHolding($hub->WireAddress(self::HR_STATE), 1);
        if ($state !== null && isset($state[0])) {
            $hub->SetVarBoolean('awayMode', ($state[0] & 0xFFFF) === 1);
        }
        $cell = $mb->readHolding($hub->WireAddress(self::HR_CELL_STATE), 1);
        if ($cell !== null && isset($cell[0]) && ($cell[0] & 0xFFFF) <= 3) {
            $hub->SetVarBoolean('bypassOpen', ($cell[0] & 0xFFFF) === 2);
            $hub->SetVarBoolean('defrost', ($cell[0] & 0xFFFF) === 3);
        }

        return $ok;
    }
}

// ===========================================================================
// RLT_HeliosGatewayDriver — Helios KWL easyControls über das Netzwerk-Gateway
// (Modbus TCP, fest Port 502 und Unit-ID 180), „Variablenprotokoll“.
//
// Quelle: Herstellerdokument „Funktions- und Schnittstellenbeschreibung Modbus
// Gateway TCP/IP – easyControls“ von easycontrols.net (liegt vor und ist die
// Grundlage; gilt laut Dokument ab Gerätesoftware 2.01). Statt Registeradressen
// gibt es Variablen „vXXXXX“: Der Name wird ab Registeradresse 1 geschrieben
// (ASCII, NUL-terminiert), danach liefert das Lesen ab Adresse 1 „vXXXXX=Wert“.
// Alle Zugriffe nur auf Holding-Register. Das Schreiben wählt nur die Variable
// aus (RLT_ModbusTcpClient::readVariable schreibt ausschließlich reine Namen,
// nie einen Wert) — das Modul bleibt rein lesend.
//
// Zuordnung (jeweils als Zeile der Variablenliste belegt):
//  v00104 Außenluft, v00105 Zuluft, v00106 Fortluft, v00107 Abluft (°C, „.1f“,
//  „-“ = kein Sensor), v00103 prozentuale Lüfteransteuerung (%), v00102
//  Lüfterstufe (0–4), v00101 Betriebsart (0 Automatik, 1 Handbetrieb), v01300
//  Anzahl der Fehler (> 0 = Sammelstörung), v01033 Restlaufzeit Filter (min).
//
// Bewusst nicht abgebildet: v01031 „Filterwechsel“ (Lese-/Schreibwert Nein/Ja,
// Bedeutung im Dokument nicht erklärt: Warnung oder Quittierung?) — deshalb
// bleibt filterWarningID leer. CO2/Feuchte (externe Fühler, „-“ = keiner
// angeschlossen) sind nicht abgebildet, die Variablen stehen fest.
//
// ⚠️ Noch an KEINEM Gerät geprüft, auch das Netz-Verhalten (Zeitverhalten,
// Mehrfachabfragen) nicht. Nicht auffindbar über die Suche: das Protokoll
// braucht einen Schreibzugriff auf ein Anforderungsregister, den die rein
// lesende Suche nie auf unbekannten Geräten ausführt.
// ===========================================================================
class RLT_HeliosGatewayDriver implements RLT_VentilationDriverInterface
{
    private const VAR_MODE        = ['v00101', 5];
    private const VAR_STAGE       = ['v00102', 5];
    private const VAR_PERCENT     = ['v00103', 6];
    private const VAR_OUTSIDE     = ['v00104', 8];
    private const VAR_SUPPLY      = ['v00105', 8];
    private const VAR_EXHAUST     = ['v00106', 8];
    private const VAR_EXTRACT     = ['v00107', 8];
    private const VAR_FILTER_MIN  = ['v01033', 9];
    private const VAR_ERRORS      = ['v01300', 5];

    public function addressOneBasedDefault(): bool
    {
        return false;
    }

    /** Das Gateway antwortet laut Hersteller nur an Port 502 und Unit-ID 180; die Formularwerte gelten hier nicht. */
    public function fixedConnection(): array
    {
        return ['port' => 502, 'unitId' => 180];
    }

    public function getBaseVars(): array
    {
        return [
            ['outsideTemp',            'Outdoor air temperature',          'F', 'NRG.Celsius', true],
            ['supplyTemp',             'Supply air temperature',           'F', 'NRG.Celsius', true],
            ['extractTemp',            'Extract air temperature',          'F', 'NRG.Celsius', true],
            ['exhaustTemp',            'Exhaust air temperature',          'F', 'NRG.Celsius', true],
            ['heatRecoveryEfficiency', 'Heat recovery efficiency (calculated)', 'F', 'NRG.Percent', true],
            ['fan1Flow',               'Fan speed',                        'F', 'NRG.Percent', true],
            ['fanStage',               'Fan stage',                        'I', '',            false],
            ['manualMode',             'Manual mode',                      'B', '',            false],
            ['faultSummary',           'Collective fault signal',          'B', '~Alert',      false],
            ['filterHoursRemaining',   'Time remaining until filter change', 'F', 'RLT.Hours', false],
        ];
    }

    public function getNotes(): array
    {
        return [
            'Helios KWL easyControls via the network gateway (Modbus TCP): based on the Helios document "Modbus Gateway TCP/IP – easyControls" (device software 2.01 or later), not yet checked on any device. The gateway only answers on TCP port 502 and unit ID 180 — the values entered in the form are ignored for this device type.',
            'Instead of register addresses the device uses variables ("v00104" …): the module writes only the name of the variable to read into the request register and then reads the answer. It never writes a value, so the module stays read-only. Because of this the network search cannot detect these devices.',
            'Fan speed in % goes into the contract field "fan flow" with the unit %; it is a speed, not an air flow in m³/h. Fault: the number of active errors (v01300) greater than 0. Filter: remaining time until the filter change (v01033) as a separate variable.',
            'Not mapped: the read/write variable "filter change" (v01031) — the document does not say whether it is a warning or an acknowledgement — and the external CO2, VOC and humidity sensors. The contract fields filter warning and air quality stay empty.',
            'Each variable needs two Modbus accesses, so a reading cycle takes a few seconds. Use a poll interval of at least 30 seconds.',
        ];
    }

    /** „25.5“ → 25.5; „-“, leer oder Text → null (kein Sensor/ungültig). */
    private static function parseNumber(?string $v): ?float
    {
        if ($v === null) {
            return null;
        }
        $v = trim($v);
        if ($v === '' || !preg_match('/^-?\d+(\.\d+)?$/', $v)) {
            return null;
        }
        return (float)$v;
    }

    public function probe($mb): ?string
    {
        // Bewusst keine Suche: das Variablenprotokoll schreibt in ein Anforderungsregister, das die rein
        // lesende Suche auf unbekannten Geräten nie anfasst.
        return null;
    }

    public function readValues($mb, $hub): bool
    {
        if (!method_exists($mb, 'readVariable')) {
            return false;
        }
        $get = function (array $var) use ($mb) {
            return $mb->readVariable($var[0], $var[1]);
        };

        $ok = true;
        $temps = [];
        $failed = 0;
        foreach (['outsideTemp' => self::VAR_OUTSIDE, 'supplyTemp' => self::VAR_SUPPLY, 'exhaustTemp' => self::VAR_EXHAUST, 'extractTemp' => self::VAR_EXTRACT] as $ident => $var) {
            $raw = $get($var);
            if ($raw === null) {
                $ok = false;
                if (++$failed >= 2 && count($temps) === 0) {
                    return false; // stummes Gerät: den Zyklus nicht noch länger blockieren
                }
                continue;
            }
            $c = self::parseNumber($raw);
            if ($c !== null && $c > -60.0 && $c < 9000.0) {
                $temps[$ident] = $c;
                $hub->SetVarFloat($ident, $c);
            }
        }
        if (isset($temps['outsideTemp'], $temps['supplyTemp'], $temps['extractTemp'])) {
            $hub->SetVarFloat('heatRecoveryEfficiency', RLT_Decode::heatRecoveryEfficiency($temps['outsideTemp'], $temps['supplyTemp'], $temps['extractTemp']));
        }

        // Alles Weitere ist Zusatz: Fehlt es, bleibt der Zyklus gültig.
        $pct = self::parseNumber($get(self::VAR_PERCENT));
        if ($pct !== null && $pct >= 0.0 && $pct <= 100.0) {
            $hub->SetVarFloat('fan1Flow', $pct);
        }
        $stage = self::parseNumber($get(self::VAR_STAGE));
        if ($stage !== null && $stage >= 0.0 && $stage <= 4.0) {
            $hub->SetVarInteger('fanStage', (int)$stage);
        }
        $mode = self::parseNumber($get(self::VAR_MODE));
        if ($mode !== null && ($mode === 0.0 || $mode === 1.0)) {
            $hub->SetVarBoolean('manualMode', $mode === 1.0);
        }
        $errors = self::parseNumber($get(self::VAR_ERRORS));
        if ($errors !== null && $errors >= 0.0 && $errors <= 32.0) {
            $hub->SetVarBoolean('faultSummary', $errors > 0.0);
        }
        $filter = self::parseNumber($get(self::VAR_FILTER_MIN));
        if ($filter !== null && $filter >= 0.0) {
            $hub->SetVarFloat('filterHoursRemaining', round($filter / 60.0, 1));
        }

        return $ok;
    }
}

class RLT_Drivers
{
    public const DRIVERS = [
        'robatherm_truecontrol' => [
            'class'      => 'RLT_RobathermTrueControlDriver',
            'caption'    => 'Robatherm TrueControl',
            'transports' => ['tcp'],
            'confidence' => 'Register list of a single system, not yet verified on hardware.',
        ],
        'pichler_lg' => [
            'class'      => 'RLT_PichlerLgDriver',
            'caption'    => 'Pichler LG (ES2020, e.g. LG 350)',
            'transports' => ['tcp', 'rtu'],
            'confidence' => 'Register list from the manufacturer (public), not yet checked on any system. Not yet verified: address base and the mapping of filter (remaining time) and air flow (m³/h).',
        ],
        'proxon_fwt' => [
            'class'      => 'RLT_ProxonFwtDriver',
            'caption'    => 'Proxon FWT 2.0 (Zimmermann)',
            'transports' => ['rtu'],
            'confidence' => 'Checked on a real FWT (21 September 2026): addresses, temperatures above 0 °C, fault 0, filter hours, operating mode. Still open: temperatures below 0 °C and the fault codes.',
        ],
        'helios_gateway' => [
            'class'      => 'RLT_HeliosGatewayDriver',
            'caption'    => 'Helios KWL easyControls (network gateway)',
            'transports' => ['tcp'],
            'confidence' => 'Based on the Helios document for the Modbus gateway (TCP port 502, unit ID 180, variable protocol), not yet checked on any device. Not found by the network search. Not mapped: filter warning, CO2/humidity sensors.',
        ],
        'helios_easycontrols' => [
            'class'      => 'RLT_HeliosEasyControlsDriver',
            'caption'    => 'Helios KWL easyControls 3.0',
            'transports' => ['rtu'],
            'confidence' => 'Register list from a third-party transcription of the Helios document (easyControls 3.0, Modbus RTU), not yet verified against the manufacturer document or on hardware. Not covered: network gateway (Modbus TCP), fault and filter status.',
        ],
    ];

    public static function create(string $key): RLT_VentilationDriverInterface
    {
        $class = (self::DRIVERS[$key] ?? self::DRIVERS['robatherm_truecontrol'])['class'];
        return new $class();
    }
}

// ===========================================================================
// RLT_HubTrait — gemeinsame Instanzlogik von RLTHub (TCP) und RLTHubGateway
// (RTU über ModBus-Gateway). Die verwendende Klasse liefert die Konstanten
// PREFIX, DEFAULT_DEVICE, TRANSPORT ('tcp'|'rtu') und die drei abstrakten
// Methoden.
// ===========================================================================
trait RLT_HubTrait
{
    use RLT_PanelTrait;

    private $rltDriver = null;

    abstract protected function rltClient(): RLT_ModbusClientInterface;

    /** Formularelemente der Verbindung (Host/Port/Unit-ID bzw. Gateway-Hinweis). */
    abstract protected function rltConnectionItems(): array;

    /** 104 = Verbindung unvollständig, 201 = Gateway/Partner fehlt, 102 = bereit. */
    abstract protected function rltConnectionStatus(): int;

    /** Ziel der Verbindung als Anzeigetext („192.0.2.10:502 (Unit-ID 1)“ bzw. Gateway mit ID/Geräte-ID), leer = keines. */
    abstract protected function rltConnectionTarget(): string;

    protected function rltCreate(): void
    {
        $this->RegisterPropertyBoolean('Active', true);
        $this->RegisterPropertyString('Location', '');
        $this->RegisterPropertyString('Device', static::DEFAULT_DEVICE);
        // 'auto' = Vorgabe des Treibers, 'one' = Wire = Doku − 1, 'zero' = Wire = Doku
        $this->RegisterPropertyString('AddressBase', 'auto');
        $this->RegisterPropertyInteger('PollInterval', 60);
        $this->RegisterPropertyBoolean('ArchiveValues', false);

        $this->RegisterAttributeInteger('LastSeenAt', 0);
        $this->rltPanelCreate();

        $this->RegisterTimer('ReadValuesTimer', 0, static::PREFIX . '_ReadValues($_IPS[\'TARGET\']);');
    }

    protected function rltApply(): void
    {
        $this->rltCreateProfiles();

        $pos = 0;
        foreach ($this->rltDriver()->getBaseVars() as $def) {
            $this->rltRegisterVar($def, $pos++);
        }
        $this->rltRegisterVar(['lastSeenAt', 'Last updated', 'I', '~UnixTimestamp', false], $pos);

        if (!(bool)$this->ReadPropertyBoolean('Active')) {
            $this->SetTimerInterval('ReadValuesTimer', 0);
            $this->SetStatus(104);
            return;
        }
        $status = $this->rltConnectionStatus();
        // Ein fehlendes Gateway meldet ReadValues() je Zyklus selbst (201),
        // der Timer muss dafür weiterlaufen; nur eine unvollständige
        // Verbindung (104) hält ihn an.
        $this->SetTimerInterval('ReadValuesTimer', $status === 104 ? 0 : max(5, (int)$this->ReadPropertyInteger('PollInterval')) * 1000);
        $this->SetStatus($status);
        if ($status === 201) {
            $this->LogMessage(RLT_Text::t('No ModBus gateway connected — select one under "Gateway" at the top of the instance form.'), KL_WARNING);
        }
    }


    // -----------------------------------------------------------------------
    // Verbund-Konvention „Verbindungen im Formular sichtbar machen“ (SUITE.md,
    // 21.09.2026): eine live berechnete Statuszeile je Verbindung mit den
    // tatsächlich gelesenen Werten und ihrer Quelle — nie ein statischer Satz.
    // -----------------------------------------------------------------------
    protected function rltStatusLine(): string
    {
        if (!(bool)$this->ReadPropertyBoolean('Active')) {
            return RLT_Text::t('ℹ️ Communication is switched off — nothing is read.');
        }
        $target = $this->rltConnectionTarget();
        if ($target === '') {
            return static::TRANSPORT === 'rtu'
                ? RLT_Text::t('ℹ️ No ModBus gateway connected — nothing is read. Select one under "Gateway" above.')
                : RLT_Text::t('ℹ️ No IP address entered yet — nothing is read.');
        }
        $seen = (int)$this->ReadAttributeInteger('LastSeenAt');
        // Verbund-Regel „IP-Gerät nicht erreichbar“ (14.12.2026): Host nennen und
        // auf eine geänderte Adresse hinweisen (z. B. neue DHCP-Zuteilung).
        if (static::TRANSPORT === 'tcp' && $this->GetStatus() === 201) {
            return RLT_Text::t('⚠️ Device at %s not reachable or no valid response (last valid response: %s). Has the address changed? A fixed address in the router is recommended. "Test connection now" shows the reason.', $target, $seen === 0 ? RLT_Text::t('none yet') : RLT_Text::time($seen));
        }
        if ($seen === 0) {
            return RLT_Text::t('⚠️ Connected to %s, but no valid response received yet. "Test connection now" shows the reason.', $target);
        }
        $when = RLT_Text::time($seen);
        if ($this->GetStatus() === 201) {
            return RLT_Text::t('⚠️ Connected to %s, but the last query failed (last valid response %s). "Test connection now" shows the reason.', $target, $when);
        }
        $provided = array_column($this->rltDriver()->getBaseVars(), 0);
        $parts = [];
        foreach (['outsideTemp' => RLT_Text::t('Outdoor air'), 'supplyTemp' => RLT_Text::t('Supply air'), 'extractTemp' => RLT_Text::t('Extract air')] as $ident => $label) {
            $vid = in_array($ident, $provided, true) ? $this->VarID($ident) : 0;
            if ($vid) {
                $parts[] = $label . ' ' . RLT_Text::number((float)GetValue($vid)) . ' °C';
            }
        }
        $vid = in_array('faultSummary', $provided, true) ? $this->VarID('faultSummary') : 0;
        if ($vid) {
            $parts[] = RLT_Text::t('Fault: %s', GetValue($vid) ? RLT_Text::t('yes') : RLT_Text::t('no'));
        }
        return RLT_Text::t('✅ Connected to %s — last valid response %s. Last read (source: the system): %s.', $target, $when, $parts ? implode(', ', $parts) : RLT_Text::t('no values'));
    }

    private function rltRefreshStatusLine(): void
    {
        $this->UpdateFormField('ConnectionStatusLine', 'caption', $this->rltStatusLine());
    }


    // -----------------------------------------------------------------------
    // Adress-Basis nach der Verbund-Konvention „Wert kommt automatisch:
    // Eingabefeld ersetzen“ (SUITE.md, 21.09.2026): Bei „automatisch“ zeigt das
    // Formular eine schreibgeschützte Zeile mit dem geltenden Wert und seiner
    // Quelle (🔗); das Auswahlfeld steckt in einem eingeklappten Panel für
    // bewusstes Überschreiben. Bei eigener Angabe bleibt es sichtbar (✏️).
    // Der automatische Wert wird NIE per UpdateFormField('value') ins Feld
    // geschrieben, sonst würde „Übernehmen“ ihn als eigene Angabe speichern.
    // -----------------------------------------------------------------------
    private function rltAddressBaseLine(string $device, string $base): string
    {
        $driverDefault = RLT_Drivers::create($device)->addressOneBasedDefault();
        $describe = function (bool $oneBased): string {
            return $oneBased ? RLT_Text::t('Documented address − 1 = wire address') : RLT_Text::t('Documented address = wire address');
        };
        if ($base === 'one' || $base === 'zero') {
            return RLT_Text::t('✏️ Address base: %s (custom setting; the device type default would be: %s)', $describe($base === 'one'), $describe($driverDefault));
        }
        $caption = RLT_Text::t(RLT_Drivers::DRIVERS[$device]['caption'] ?? $device);
        return RLT_Text::t('🔗 Address base: %s (automatic, device type default %s)', $describe($driverDefault), $caption);
    }

    private function rltAddressBaseItems(string $device, string $base): array
    {
        $select = [
            'type'     => 'Select',
            'name'     => 'AddressBase',
            'caption'  => RLT_Text::t('Address base of the register list'),
            'options'  => [
                ['caption' => RLT_Text::t('automatic (device type default)'), 'value' => 'auto'],
                ['caption' => RLT_Text::t('Documented address − 1 = wire address (1-based list)'), 'value' => 'one'],
                ['caption' => RLT_Text::t('Documented address = wire address'), 'value' => 'zero'],
            ],
            'onChange' => static::PREFIX . '_OnChangeAddressBase($id, $Device, $AddressBase);',
        ];
        $help = [
            'type'    => 'PopupButton',
            'caption' => RLT_Text::t('What does the address base of the register list mean?'),
            'width'   => '480px',
            'popup'   => [
                'caption' => RLT_Text::t('Address base of the register list'),
                'items'   => [
                    ['type' => 'Label', 'caption' => RLT_Text::t('Manufacturer lists often count registers from 1 (Modicon convention), but on the wire Modbus counts from 0. Whether the address from the list still has to be reduced by 1 depends on the device.')],
                    ['type' => 'Label', 'caption' => RLT_Text::t('The default of the selected device type applies automatically. If the system returns zero values, errors or obviously wrong values, you can try the other choice under "Use a custom address base instead" and click "Test connection now".')],
                    ['type' => 'Label', 'caption' => RLT_Text::t('Whether the default of a device type is correct is stated in the panel "Documentation & help".')],
                ],
            ],
        ];
        $line = RLT_Ui::line('AddressBaseLine', $this->rltAddressBaseLine($device, $base));
        if ($base === 'one' || $base === 'zero') {
            return [$line, $help, $select];
        }
        return [
            $line,
            $help,
            ['type' => 'ExpansionPanel', 'caption' => RLT_Text::t('Use a custom address base instead'), 'expanded' => false, 'items' => [$select]],
        ];
    }

    private function rltUpdateAddressBaseLine(string $device, string $addressBase): void
    {
        $caption = $this->rltAddressBaseLine($device, $addressBase);
        $this->UpdateFormField('AddressBaseLine', 'caption', $caption);
        $this->UpdateFormField('AddressBaseLine', 'color', RLT_Ui::color($caption));
    }

    public function OnChangeAddressBase(string $device, string $addressBase): void
    {
        $this->rltUpdateAddressBaseLine($device, $addressBase);
    }

    public function OnChangeDevice(string $device, string $addressBase): void
    {
        $this->UpdateFormField('DeviceConfidence', 'caption', 'ℹ️ ' . RLT_Text::t(RLT_Drivers::DRIVERS[$device]['confidence'] ?? ''));
        // Die Adress-Basis-Zeile folgt der Auswahl im offenen Formular, nicht dem Speicherstand.
        $this->rltUpdateAddressBaseLine($device, $addressBase);
    }

    public function GetConfigurationForm()
    {
        // Abgleich mit Geschwister-Instanzen hier, nicht in ApplyChanges (beim Neuladen evtl. noch nicht geladen).
        $this->rltAdoptDismissFromSibling();
        $options = [];
        foreach (RLT_Drivers::DRIVERS as $key => $def) {
            if (in_array(static::TRANSPORT, $def['transports'], true)) {
                $options[] = ['caption' => RLT_Text::t($def['caption']), 'value' => $key];
            }
        }
        $device = (string)$this->ReadPropertyString('Device');
        $notes = [];
        foreach ($this->rltDriver()->getNotes() as $line) {
            $notes[] = ['type' => 'Label', 'caption' => RLT_Text::t($line)];
        }

        $libraryInfo = @json_decode((string)@file_get_contents(__DIR__ . '/../library.json'), true);
        $version = (is_array($libraryInfo) && isset($libraryInfo['version'])) ? (string)$libraryInfo['version'] : '?';

        $transportNote = static::TRANSPORT === 'rtu'
            ? RLT_Text::t('RS485/Modbus RTU runs via Symcon\'s ModBus gateway (Serial Port → ModBus Gateway → this instance). This also applies to the built-in RS485 port of a Symbox — it is not an external gateway and can only be reached this way. You connect systems with Modbus TCP using RLTHub.')
            : RLT_Text::t('This instance uses Modbus TCP. An external RTU→TCP converter (e.g. for RS485 devices) works with it as well. The built-in RS485 port of a Symbox, however, is not an external gateway — the RLTHubGateway module exists for that.');

        $fach = [
            ['type' => 'CheckBox', 'name' => 'Active', 'caption' => RLT_Text::t('Communication active')],
            ['type' => 'ValidationTextBox', 'name' => 'Location', 'caption' => RLT_Text::t('Name / location (optional)')],
            ['type' => 'Label', 'caption' => RLT_Text::t('ℹ️ The preselected device type is only the first entry of the list — please choose the one that matches your own system.')],
            [
                'type'     => 'Select',
                'name'     => 'Device',
                'caption'  => RLT_Text::t('Device type'),
                'options'  => $options,
                'onChange' => static::PREFIX . '_OnChangeDevice($id, $Device, $AddressBase);',
            ],
            [
                'type'    => 'Label',
                'name'    => 'DeviceConfidence',
                'caption' => 'ℹ️ ' . RLT_Text::t(RLT_Drivers::DRIVERS[$device]['confidence'] ?? ''),
            ],
            [
                'type'     => 'ExpansionPanel',
                'caption'  => RLT_Text::t('🔌 Connection'),
                'expanded' => true,
                'items'    => array_merge([['type' => 'Label', 'name' => 'ConnectionStatusLine', 'caption' => $this->rltStatusLine()]], $this->rltConnectionItems(), [
                    ...$this->rltAddressBaseItems($device, (string)$this->ReadPropertyString('AddressBase')),
                    ['type' => 'NumberSpinner', 'name' => 'PollInterval', 'caption' => RLT_Text::t('Polling interval'), 'minimum' => 5, 'maximum' => 3600, 'suffix' => ' s'],
                    ['type' => 'CheckBox', 'name' => 'ArchiveValues', 'caption' => RLT_Text::t('Record measured values in the archive (temperatures, efficiency, filter runtime …)')],
                    ['type' => 'Button', 'caption' => RLT_Text::t('🔎  Test connection now'), 'onClick' => 'echo ' . static::PREFIX . '_TestConnection($id);'],
                ]),
            ],
        ];

        $doku = [
            'type'     => 'ExpansionPanel',
            'caption'  => RLT_Text::t('📖 Documentation & help'),
            'expanded' => false,
            'items'    => array_merge([
                ['type' => 'Label', 'caption' => RLT_Text::t('%s version %s — verification status per device type: see below.', static::MODULE_NAME, $version)],
                ['type' => 'Label', 'caption' => RLT_Text::t('Provides the NRG-Stack contract Type=>\'ventilation\' (contractVersion 1.1, agreed with the EMS). Read-only — the module does not control the system.')],
                ['type' => 'Label', 'caption' => $transportNote],
                ['type' => 'Label', 'caption' => RLT_Text::t('If a query fails, the instance status shows "Connection error" and a single message appears in the Symcon log. "Test connection now" shows the reason.')],
            ], $notes),
        ];

        $form = [
            'elements' => array_merge($this->rltPanelsTop(), [$doku], $fach, $this->rltPanelsBottom()),
            'status'   => [
                ['code' => 104, 'icon' => 'inactive', 'caption' => RLT_Text::t('Inactive or connection incomplete.')],
                ['code' => 102, 'icon' => 'active',   'caption' => RLT_Text::t('Active.')],
                ['code' => 201, 'icon' => 'error',    'caption' => RLT_Text::t('Connection error — device or ModBus gateway not reachable.')],
            ],
        ];
        return json_encode($form);
    }

    // -----------------------------------------------------------------------
    // Lesezyklus
    // -----------------------------------------------------------------------

    /** @return array{0:bool,1:RLT_ModbusClientInterface} */
    private function rltReadCycle(): array
    {
        $mb = $this->rltClient();
        $ok = $this->rltDriver()->readValues($mb, $this);
        $mb->close();
        return [$ok, $mb];
    }

    private function rltMarkSeen(): void
    {
        $now = time();
        $this->WriteAttributeInteger('LastSeenAt', $now);
        $this->SetVarInteger('lastSeenAt', $now);
    }

    private function rltFailureReason($mb): string
    {
        $reason = (is_object($mb) && property_exists($mb, 'lastError')) ? (string)$mb->lastError : '';
        return $reason !== '' ? ' (' . $reason . ')' : '';
    }

    public function ReadValues()
    {
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        if (!(bool)$this->ReadPropertyBoolean('Active') || $this->rltConnectionStatus() === 104) {
            return;
        }
        $previous = $this->GetStatus();
        // Kein ModBus-Gateway verbunden: gar nicht erst abfragen, sondern den
        // wahren Grund melden (sonst steht „Regler antwortet nicht“ im Protokoll).
        if ($this->rltConnectionStatus() === 201) {
            $this->SetStatus(201);
            if ($previous !== 201) {
                $this->LogMessage(RLT_Text::t('No ModBus gateway connected — select one under "Gateway" at the top of the instance form.'), KL_WARNING);
            }
            return;
        }
        [$ok, $mb] = $this->rltReadCycle();

        if ($ok) {
            $this->rltMarkSeen();
            $this->SetStatus(102);
            return;
        }
        $this->SetStatus(201);
        // Dauerhaft loggen, aber nur beim Übergang — nicht bei jedem Takt.
        if ($previous !== 201) {
            $this->LogMessage(static::TRANSPORT === 'tcp'
                ? RLT_Text::t('Device at %s not reachable or no valid response%s. Has the address changed? A fixed address in the router is recommended.', $this->rltConnectionTarget(), $this->rltFailureReason($mb))
                : RLT_Text::t('System not reachable or no valid response%s.', $this->rltFailureReason($mb)), KL_WARNING);
        }
    }

    public function TestConnection(): string
    {
        $result = $this->rltTestConnection();
        // Kopfzeile nach der Aktion auffrischen (erst speichern, dann anzeigen).
        $this->rltRefreshStatusLine();
        return $result;
    }

    private function rltTestConnection(): string
    {
        if ($this->rltConnectionStatus() === 104) {
            return RLT_Text::t('❌ Connection incomplete — check host/port/unit ID.');
        }
        if ($this->rltConnectionStatus() === 201) {
            $this->SetStatus(201);
            return RLT_Text::t('❌ No ModBus gateway connected — select a ModBus gateway under "Gateway" above (Serial Port → ModBus Gateway).');
        }
        [$ok, $mb] = $this->rltReadCycle();

        if ($ok) {
            $this->rltMarkSeen();
            $this->SetStatus(102);
            return RLT_Text::t('✅ Connection successful, values updated.');
        }
        $this->SetStatus(201);
        return RLT_Text::t('❌ Connection failed or no valid response%s — check the connection, address base and device type.', $this->rltFailureReason($mb));
    }

    // -----------------------------------------------------------------------
    // Cross-Modul-Vertrag `Type=>'ventilation'` (SUITE.md, 1.0). Liste, damit
    // eine spätere Aufteilung die Signatur nicht bricht. Felder, die der
    // gewählte Treiber nicht liefert, stehen auf 0 (= „Datenquelle liefert das
    // nicht").
    // -----------------------------------------------------------------------

    public function GetFunctions(): array
    {
        $provided = array_column($this->rltDriver()->getBaseVars(), 0);
        $id = function (string $ident) use ($provided): int {
            return in_array($ident, $provided, true) ? $this->VarID($ident) : 0;
        };
        $location = (string)$this->ReadPropertyString('Location');
        return [[
            'contractVersion'          => '1.1',
            'contractType'             => 'ventilation',
            'Type'                     => 'ventilation',
            'instanceID'               => $this->InstanceID,
            'Caption'                  => $location !== '' ? $location : IPS_GetName($this->InstanceID),
            'Measured'                 => true,
            'unit'                     => in_array('co2', $provided, true) ? 'ppm' : '',
            'reachable'                => $this->GetStatus() === 102,
            'outsideTempID'            => $id('outsideTemp'),
            'supplyTempID'             => $id('supplyTemp'),
            'extractTempID'            => $id('extractTemp'),
            'co2ID'                    => $id('co2'),
            'heatRecoveryEfficiencyID' => $id('heatRecoveryEfficiency'),
            'filterRuntimeHoursID'     => $id('filterRuntimeHours'),
            'filterWarningID'          => $id('filterAlarm'),
            'fan1FlowID'               => $id('fan1Flow'),
            'fan2FlowID'               => $id('fan2Flow'),
            'fanFlowUnit'              => $this->rltFanFlowUnit(),
            'faultSummaryID'           => $id('faultSummary'),
            'lastSeenAt'               => (int)$this->ReadAttributeInteger('LastSeenAt'),
            'pollInterval'             => (int)$this->ReadPropertyInteger('PollInterval'),
        ]];
    }

    /** Einheit der Volumenstrom-Variablen für den Vertrag (SUITE.md ventilation 1.1): 'm3/h', '%' oder '' (unbekannt). */
    private function rltFanFlowUnit(): string
    {
        foreach ($this->rltDriver()->getBaseVars() as $def) {
            if ($def[0] === 'fan1Flow' || $def[0] === 'fan2Flow') {
                if ($def[3] === 'RLT.Flow') {
                    return 'm3/h';
                }
                if ($def[3] === 'NRG.Percent') {
                    return '%';
                }
            }
        }
        return '';
    }

    // -----------------------------------------------------------------------
    // Für die Treiber (public, damit sie über $hub->… erreichbar sind)
    // -----------------------------------------------------------------------

    public function SetVarFloat(string $ident, float $value): void
    {
        $vid = $this->VarID($ident);
        if ($vid) {
            SetValueFloat($vid, is_finite($value) ? $value : 0.0);
        }
    }

    public function SetVarInteger(string $ident, int $value): void
    {
        $vid = $this->VarID($ident);
        if ($vid) {
            SetValueInteger($vid, $value);
        }
    }

    public function SetVarBoolean(string $ident, bool $value): void
    {
        $vid = $this->VarID($ident);
        if ($vid) {
            SetValueBoolean($vid, $value);
        }
    }

    /** Doku-Adresse -> Wire-Adresse laut Property 'AddressBase' bzw. Treiber-Vorgabe. */
    public function WireAddress(int $documented): int
    {
        $base = (string)$this->ReadPropertyString('AddressBase');
        $oneBased = $base === 'one' || ($base !== 'zero' && $this->rltDriver()->addressOneBasedDefault());
        return $oneBased ? $documented - 1 : $documented;
    }

    private function VarID(string $ident): int
    {
        // Achtung Reihenfolge: (Ident, Eltern-ID).
        $vid = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        return $vid ? (int)$vid : 0;
    }

    private function rltDriver(): RLT_VentilationDriverInterface
    {
        if ($this->rltDriver === null) {
            $this->rltDriver = RLT_Drivers::create((string)$this->ReadPropertyString('Device'));
        }
        return $this->rltDriver;
    }

    // -----------------------------------------------------------------------
    // Variablen-/Profilverwaltung
    // -----------------------------------------------------------------------

    private function rltRegisterVar(array $def, int $pos): void
    {
        [$ident, $caption, $type, $profile, $archive] = $def;
        $caption = RLT_Text::t($caption);
        switch ($type) {
            case 'F':
                $this->RegisterVariableFloat($ident, $caption, $profile, $pos);
                break;
            case 'I':
                $this->RegisterVariableInteger($ident, $caption, $profile, $pos);
                break;
            case 'B':
                $this->RegisterVariableBoolean($ident, $caption, $profile, $pos);
                break;
            default:
                return;
        }
        $vid = $this->VarID($ident);
        if ($archive && $vid && (bool)$this->ReadPropertyBoolean('ArchiveValues')) {
            $archiveIDs = IPS_GetInstanceListByModuleID('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
            if (count($archiveIDs) > 0) {
                AC_SetLoggingStatus($archiveIDs[0], $vid, true);
                AC_SetAggregationType($archiveIDs[0], $vid, 0);
            }
        }
    }

    private function rltCreateProfiles(): void
    {
        // Gemeinsame NRG-Stack-Profile: nur anlegen, wenn sie fehlen (RLTHub
        // ist nicht Eigentümer, Vorbild MeterHub ensureSharedProfile()).
        foreach ([['NRG.Celsius', ' °C', 1, 'Temperature'], ['NRG.Percent', ' %', 1, '']] as [$name, $suffix, $digits, $icon]) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, VARIABLETYPE_FLOAT);
                IPS_SetVariableProfileDigits($name, $digits);
                IPS_SetVariableProfileText($name, '', $suffix);
                if ($icon !== '') {
                    IPS_SetVariableProfileIcon($name, $icon);
                }
            }
        }
        // Modulspezifisch (RLTHub bleibt Eigentümer).
        foreach ([['RLT.Ppm', ' ppm', 0], ['RLT.Hours', ' h', 0], ['RLT.Flow', ' m³/h', 0]] as [$name, $suffix, $digits]) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, VARIABLETYPE_FLOAT);
                IPS_SetVariableProfileDigits($name, $digits);
                IPS_SetVariableProfileText($name, '', $suffix);
            }
        }
    }
}
