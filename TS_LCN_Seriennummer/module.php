<?php

declare(strict_types=1);

class TS_LCN_Seriennummer extends IPSModule
{
    private const LCN_MODULE_GUID = '{0E31FED6-E465-4621-95D4-AAF2683C41EC}'; // LCN Module
    private const CLIENT_SOCKET   = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}'; // Client Socket

    // Telegramm: =M000161.SN0D0816772301FW010101HW011
    private const TELEGRAM = '/=M(\d{3})(\d{3})\.SN([0-9A-F]{12})FW([0-9A-F]{6})HW(\d{3})/';

    private const ARM_SECONDS = 30; // so lange gilt die Reset-Freigabe

    public function Create()
    {
        parent::Create();

        $this->ConnectParent(self::CLIENT_SOCKET);

        $this->RegisterPropertyInteger('Segment', 0);
        $this->RegisterPropertyString('Exclude', '');
        $this->RegisterPropertyInteger('QueryPauseMs', 300);
        $this->RegisterPropertyInteger('ResetPauseSec', 2);
        $this->RegisterPropertyInteger('MaxAgeMin', 10);
        $this->RegisterPropertyBoolean('VisuReset', true);

        $this->RegisterTimer('Disarm', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Disarm\', 0);');

        $this->SetVisualizationType(1); // Kachel-Visualisierung
    }

    public function Destroy()
    {
        parent::Destroy();
        $p = 'TSSN.Module.' . $this->InstanceID;
        if (IPS_VariableProfileExists($p)) {
            @IPS_DeleteVariableProfile($p);
        }
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->SetBuffer('RX', '');

        $this->ensureProfiles();
        $this->refreshModuleProfile();

        $this->RegisterVariableString('StatusText', 'Status', '', 5);
        $this->RegisterVariableInteger('ActionQuery', 'SN aller Module abfragen', 'TSSN.Query', 10);
        $this->RegisterVariableString('Overview', 'SN-Übersicht', '~HTMLBox', 30);
        $this->RegisterVariableBoolean('ResetEnabled', 'Reset freigeben (' . self::ARM_SECONDS . ' s)', '~Switch', 20);
        $this->RegisterVariableInteger('SelectedModule', 'Modul für Reset', 'TSSN.Module.' . $this->InstanceID, 21);
        $this->RegisterVariableInteger('ActionResetSelected', 'Gewähltes Modul zurücksetzen', 'TSSN.ResetModule', 22);
        $this->RegisterVariableInteger('ActionResetAll', 'ALLE Module zurücksetzen', 'TSSN.ResetAll', 23);
        $this->RegisterVariableString('LastReport', 'Letzter Reset-Bericht', '', 1000);

        foreach (['ActionQuery', 'ResetEnabled', 'SelectedModule', 'ActionResetSelected', 'ActionResetAll'] as $ident) {
            $this->EnableAction($ident);
        }

        $this->SetTimerInterval('Disarm', 0);
        $this->SetValue('ResetEnabled', false);

        // Auswahl muss ein vorhandenes Modul sein
        $mods = array_keys($this->moduleInstances());
        if ($mods && !in_array($this->GetValue('SelectedModule'), $mods, true)) {
            $this->SetValue('SelectedModule', $mods[0]);
        }

        $this->migrateSerials();
        $this->refreshViews();
    }

    // ---------------------------------------------------------------
    // Empfang: SN-Antworten vom Client Socket auswerten
    // ---------------------------------------------------------------
    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        $buf  = $this->GetBuffer('RX') . (string)($data['Buffer'] ?? '');

        // Die Telegramme haben feste Laenge, daher unabhaengig vom Zeilenende auswertbar
        if (preg_match_all(self::TELEGRAM, $buf, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                $ident = sprintf('M%s%sSN', $m[1], $m[2]);
                $sn    = $m[3]; // als HEX speichern, umgerechnet wird erst beim Reset

                $this->RegisterVariableString($ident, $ident, '', 10);
                $this->SetValue($ident, $sn);
                $this->SendDebug('SN', sprintf('%s = %s (FW %s, HW %s)', $ident, $sn, $m[4], $m[5]), 0);
            }
            $buf = preg_replace(self::TELEGRAM, '', $buf);
            $this->refreshViews();
        }

        // Nur einen kurzen Rest fuer angefangene Telegramme behalten
        $this->SetBuffer('RX', substr((string)$buf, -128));
    }

    // ---------------------------------------------------------------
    // Aktionen aus Formular, WebFront und Kachel-Visu
    // ---------------------------------------------------------------
    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'QuerySN': // Button im Konfigurationsformular
                $count = count($this->moduleInstances());
                $secs  = (int)ceil($count * $this->ReadPropertyInteger('QueryPauseMs') / 1000) + 2;
                $this->UpdateFormField('QueryStatus', 'caption', "SN-Abfrage laeuft ($count Module, ca. $secs Sekunden). Bitte warten ...");
                $n = $this->runQuery();
                $this->UpdateFormField('QueryStatus', 'caption', "Fertig: SN-Abfrage an $n Module gesendet. Die Variablen sind aktualisiert.");
                break;

            case 'ActionQuery': // WebFront / Kachel: laeuft im Hintergrund
                $count = count($this->moduleInstances());
                $secs  = (int)ceil($count * $this->ReadPropertyInteger('QueryPauseMs') / 1000) + 2;
                $this->setInfo("SN-Abfrage läuft ($count Module, ca. $secs Sekunden) ...");
                IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ", 'QueryRun', 0);");
                break;

            case 'QueryRun':
                $this->runQuery();
                break;

            case 'ResetEnabled':
                $this->setArmed((bool)$Value);
                break;

            case 'Disarm':
                $this->setArmed(false);
                break;

            case 'SelectedModule':
                $this->SetValue('SelectedModule', (int)$Value);
                $this->refreshViews();
                break;

            case 'ActionResetSelected':
                $this->visuReset(false);
                break;

            case 'ActionResetAll':
                $this->visuReset(true);
                break;

            default:
                throw new Exception('Invalid Ident: ' . $Ident);
        }
    }

    // ---------------------------------------------------------------
    // Kachel-Visualisierung
    // ---------------------------------------------------------------
    public function GetVisualizationTile()
    {
        $html = file_get_contents(__DIR__ . '/module.html');
        $init = '<script>handleMessage(' . json_encode($this->tileJson($this->rows())) . ');</script>';
        return $html . $init;
    }

    // ---------------------------------------------------------------
    // Oeffentliche Funktionen (TSSN_...)
    // ---------------------------------------------------------------

    // SN-Abfrage an alle Module des Segments. Antworten kommen asynchron.
    public function QuerySN(): int
    {
        $n = 0;
        foreach ($this->moduleInstances() as $modul => $instanceID) {
            LCN_SendCommand($instanceID, 'SN', '');
            $n++;
            IPS_Sleep($this->ReadPropertyInteger('QueryPauseMs'));
        }
        return $n;
    }

    // SN-Abfrage an ein einzelnes Modul
    public function QueryModule(int $Module): bool
    {
        $inst = $this->moduleInstances();
        if (!isset($inst[$Module])) {
            return false;
        }
        return LCN_SendCommand($inst[$Module], 'SN', '');
    }

    // Zuletzt empfangene SN als HEX (12 Zeichen, z. B. 0D0816772301) oder '' wenn unbekannt
    public function GetSerial(int $Module): string
    {
        $ident = sprintf('M%03d%03dSN', $this->ReadPropertyInteger('Segment'), $Module);
        $vid   = @$this->GetIDForIdent($ident);
        return $vid ? (string)$this->GetValue($ident) : '';
    }

    // Dieselbe SN als 18 Stellen dezimal (so wird sie fuer X3 gesendet) oder ''
    public function GetSerialDecimal(int $Module): string
    {
        $hex = $this->GetSerial($Module);
        return preg_match('/^[0-9A-F]{12}$/', $hex) ? $this->hexToDec($hex) : '';
    }

    // Reset aller Module des Segments. $Execute = false: nur Vorschau.
    public function ResetAll(bool $Execute): string
    {
        return $this->doReset(null, $Execute);
    }

    // Reset eines einzelnen Moduls. $Execute = false: nur Vorschau.
    public function ResetModule(int $Module, bool $Execute): string
    {
        return $this->doReset($Module, $Execute);
    }

    // ---------------------------------------------------------------
    // Intern: Abfrage und Reset
    // ---------------------------------------------------------------
    private function runQuery(): int
    {
        $sem = 'TSSN_Query_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 100)) {
            return 0; // es laeuft schon eine Abfrage
        }
        try {
            $n = $this->QuerySN();
            IPS_Sleep(1500); // letzte Antworten abwarten
            $this->refreshModuleProfile();
            $this->refreshViews();
            $this->setInfo("Fertig: SN-Abfrage an $n Module gesendet.");
        } finally {
            IPS_SemaphoreLeave($sem);
        }
        return $n;
    }

    private function setArmed(bool $on): void
    {
        if ($on && !$this->ReadPropertyBoolean('VisuReset')) {
            $this->SetValue('ResetEnabled', false);
            $this->setInfo('Reset über die Visualisierung ist in der Instanz deaktiviert.');
            return;
        }
        $this->SetValue('ResetEnabled', $on);
        $this->SetTimerInterval('Disarm', $on ? self::ARM_SECONDS * 1000 : 0);
        $this->setInfo($on ? 'Reset freigegeben für ' . self::ARM_SECONDS . ' Sekunden.' : 'Reset-Freigabe beendet.');
    }

    private function visuReset(bool $all): void
    {
        if (!$this->ReadPropertyBoolean('VisuReset')) {
            $this->setInfo('Reset über die Visualisierung ist in der Instanz deaktiviert.');
            return;
        }
        if (!$this->GetValue('ResetEnabled')) {
            $this->setInfo('Kein Reset: erst "Reset freigeben" einschalten.');
            return;
        }
        $this->setArmed(false); // Freigabe gilt nur fuer einen Reset

        if ($all) {
            $this->setInfo('Reset aller Module gestartet ...');
            IPS_RunScriptText('TSSN_ResetAll(' . $this->InstanceID . ', true);');
        } else {
            $m = $this->GetValue('SelectedModule');
            $this->setInfo("Reset von Modul $m gestartet ...");
            IPS_RunScriptText('TSSN_ResetModule(' . $this->InstanceID . ', ' . $m . ', true);');
        }
    }

    // Aeltere Fassungen speicherten die SN als 18 Stellen dezimal. Diese Werte werden geleert
    // (Umrechnen wuerde den Zeitstempel erneuern und alte Werte als frisch erscheinen lassen).
    private function migrateSerials(): void
    {
        $segment = $this->ReadPropertyInteger('Segment');
        foreach ($this->moduleInstances() as $modul => $instanceID) {
            $ident = sprintf('M%03d%03dSN', $segment, $modul);
            if (!@$this->GetIDForIdent($ident)) {
                continue;
            }
            if (preg_match('/^\d{18}$/', (string)$this->GetValue($ident))) {
                $this->SetValue($ident, '');
            }
        }
    }

    private function hexToDec(string $hex): string
    {
        $r = '';
        foreach (str_split($hex, 2) as $byte) {
            $r .= sprintf('%03d', hexdec($byte));
        }
        return $r;
    }

    // [Modulnummer => InstanzID] aller LCN-Module im eingestellten Segment (Nummern 5 bis 254)
    private function moduleInstances(): array
    {
        $segment = $this->ReadPropertyInteger('Segment');
        $result  = [];
        foreach (IPS_GetInstanceListByModuleID(self::LCN_MODULE_GUID) as $id) {
            $cfg = json_decode(IPS_GetConfiguration($id), true);
            if ((int)($cfg['Segment'] ?? -1) !== $segment) {
                continue;
            }
            $modul = (int)($cfg['Target'] ?? 0);
            if ($modul < 5 || $modul > 254 || isset($result[$modul])) {
                continue;
            }
            $result[$modul] = $id;
        }
        ksort($result);
        return $result;
    }

    private function excludeList(): array
    {
        $list = array_map('intval', array_filter(array_map('trim', explode(',', $this->ReadPropertyString('Exclude'))), 'strlen'));
        return array_values($list);
    }

    // Ziele mit gueltiger, frischer SN einsammeln
    private function targets(?int $only, array &$problems): array
    {
        $segment = $this->ReadPropertyInteger('Segment');
        $maxAge  = $this->ReadPropertyInteger('MaxAgeMin') * 60;
        $exclude = $this->excludeList();
        $inst    = $this->moduleInstances();
        $targets = [];

        if ($only !== null) {
            if ($only < 5 || $only > 254) {
                $problems[] = "Modul $only: erlaubt sind nur die Nummern 5 bis 254";
                return [];
            }
            if (!isset($inst[$only])) {
                $problems[] = "Modul $only: keine LCN-Instanz in Segment $segment";
                return [];
            }
            $inst = [$only => $inst[$only]];
        }

        foreach ($inst as $modul => $instanceID) {
            if ($only === null && in_array($modul, $exclude, true)) {
                $problems[] = "Modul $modul: ausgeschlossen";
                continue;
            }
            $ident = sprintf('M%03d%03dSN', $segment, $modul);
            $vid   = @$this->GetIDForIdent($ident);
            if (!$vid) {
                $problems[] = "Modul $modul: keine SN bekannt, erst SN abfragen";
                continue;
            }
            $sn  = (string)$this->GetValue($ident);
            $age = time() - IPS_GetVariable($vid)['VariableUpdated'];
            if (!preg_match('/^[0-9A-F]{12}$/', $sn)) {
                $problems[] = "Modul $modul: SN ungueltig ('$sn')";
                continue;
            }
            if ($age > $maxAge) {
                $problems[] = "Modul $modul: SN zu alt (" . round($age / 60) . ' min), SN neu abfragen';
                continue;
            }
            // 'sn' = HEX (Anzeige), 'dec' = 18 Stellen dezimal (wird gesendet)
            $targets[$modul] = ['id' => $instanceID, 'sn' => $sn, 'dec' => $this->hexToDec($sn)];
        }
        return $targets;
    }

    private function doReset(?int $only, bool $Execute): string
    {
        $segment  = $this->ReadPropertyInteger('Segment');
        $problems = [];
        $targets  = $this->targets($only, $problems);

        $out = count($targets) . " Modul(e) bereit fuer Reset (Segment $segment):\n";
        foreach ($targets as $modul => $t) {
            $out .= sprintf("  Modul %3d | Instanz %5d | SN %s (gesendet als %s)\n", $modul, $t['id'], $t['sn'], $t['dec']);
        }
        if ($problems) {
            $out .= "\nUebersprungen:\n  " . implode("\n  ", $problems) . "\n";
        }

        if (!$Execute) {
            return $out . "\nVORSCHAU: es wurde nichts gesendet.\n";
        }

        if (!$targets) {
            $this->setInfo('Kein Reset gesendet: ' . ($problems ? implode('; ', $problems) : 'keine Module'));
            return $out . "\nNichts zu tun, es wurde nichts gesendet.\n";
        }

        $sem = 'TSSN_Reset_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 1000)) {
            $this->setInfo('Es läuft bereits ein Reset.');
            return "Es laeuft bereits ein Reset.\n";
        }

        $ok   = 0;
        $fail = [];
        try {
            foreach ($targets as $modul => $t) {
                $this->setInfo("Reset läuft: Modul $modul ...");

                // X3: Modul per SN (6 Bytes, DEZIMAL 18 Stellen) in den Programmiermodus versetzen.
                // Schlaegt das fehl, wird kein Reset gesendet.
                if (!LCN_SendCommand($t['id'], 'X3', '120' . $t['dec'])) {
                    $fail[] = $modul;
                    continue;
                }
                // X2: Reset ausloesen
                IPS_Sleep(1000);
                if (LCN_SendCommand($t['id'], 'X2', '121170085')) {
                    $ok++;
                } else {
                    $fail[] = $modul;
                }
                IPS_Sleep($this->ReadPropertyInteger('ResetPauseSec') * 1000);
            }
        } finally {
            IPS_SemaphoreLeave($sem);
        }

        $out .= "\nReset gesendet: $ok Modul(e)";
        if ($fail) {
            $out .= ', Fehler bei Modul: ' . implode(', ', $fail);
        }
        $out .= "\n";

        $this->SetValue('LastReport', date('d.m.Y H:i:s') . "\n" . $out);
        $this->LogMessage(trim($out), KL_MESSAGE);
        $this->setInfo("Reset beendet: $ok Modul(e) gesendet" . ($fail ? ', Fehler bei Modul ' . implode(', ', $fail) : '') . '.');
        return $out;
    }

    // ---------------------------------------------------------------
    // Intern: Darstellung
    // ---------------------------------------------------------------
    private function ensureProfiles(): void
    {
        $buttons = [
            'TSSN.Query'       => 'SN abfragen',
            'TSSN.ResetModule' => 'Modul zurücksetzen',
            'TSSN.ResetAll'    => 'ALLE zurücksetzen',
        ];
        foreach ($buttons as $name => $text) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, 1);
            }
            IPS_SetVariableProfileAssociation($name, 1, $text, '', -1);
        }
    }

    // Auswahlliste "Modul fuer Reset" passend zu den vorhandenen LCN-Modulen
    private function refreshModuleProfile(): void
    {
        $p = 'TSSN.Module.' . $this->InstanceID;
        if (!IPS_VariableProfileExists($p)) {
            IPS_CreateVariableProfile($p, 1);
        }
        foreach (IPS_GetVariableProfile($p)['Associations'] ?? [] as $a) {
            IPS_SetVariableProfileAssociation($p, $a['Value'], '', '', -1);
        }
        foreach ($this->moduleInstances() as $modul => $instanceID) {
            IPS_SetVariableProfileAssociation($p, $modul, $modul . '  ' . IPS_GetName($instanceID), '', -1);
        }
    }

    private function setInfo(string $text): void
    {
        $this->SetValue('StatusText', date('H:i:s') . '  ' . $text);
        $this->UpdateVisualizationValue($this->tileJson($this->rows()));
    }

    private function refreshViews(): void
    {
        $rows = $this->rows();
        $this->SetValue('Overview', $this->overviewHtml($rows));
        $this->UpdateVisualizationValue($this->tileJson($rows));
    }

    private function ageText(int $sec): string
    {
        if ($sec < 60) {
            return 'gerade eben';
        }
        if ($sec < 3600) {
            return floor($sec / 60) . ' Min';
        }
        if ($sec < 86400) {
            return floor($sec / 3600) . ' Std';
        }
        return floor($sec / 86400) . ' Tage';
    }

    private function rows(): array
    {
        $segment = $this->ReadPropertyInteger('Segment');
        $rows    = [];
        foreach ($this->moduleInstances() as $modul => $instanceID) {
            $ident = sprintf('M%03d%03dSN', $segment, $modul);
            $vid   = @$this->GetIDForIdent($ident);
            $sn    = '';
            $age   = '—';
            if ($vid && (string)$this->GetValue($ident) !== '') {
                $sn  = implode(' ', str_split((string)$this->GetValue($ident), 2)); // HEX in Byte-Gruppen
                $age = $this->ageText(time() - IPS_GetVariable($vid)['VariableUpdated']);
            }
            $rows[] = ['m' => $modul, 'name' => IPS_GetName($instanceID), 'sn' => $sn, 'age' => $age];
        }
        return $rows;
    }

    private function overviewHtml(array $rows): string
    {
        $line = 'border-bottom:1px solid rgba(128,128,128,.35);padding:3px 8px;';
        $h  = '<table style="width:100%;border-collapse:collapse;font-size:13px">';
        $h .= '<tr><th style="' . $line . 'text-align:right">Modul</th><th style="' . $line . 'text-align:left">Name</th>'
            . '<th style="' . $line . 'text-align:left">Seriennummer</th><th style="' . $line . 'text-align:left">Stand</th></tr>';
        foreach ($rows as $r) {
            $h .= '<tr><td style="' . $line . 'text-align:right">' . $r['m'] . '</td>'
                . '<td style="' . $line . '">' . htmlspecialchars($r['name']) . '</td>'
                . '<td style="' . $line . 'font-family:monospace">' . ($r['sn'] !== '' ? $r['sn'] : '—') . '</td>'
                . '<td style="' . $line . '">' . $r['age'] . '</td></tr>';
        }
        return $h . '</table>';
    }

    private function tileJson(array $rows): string
    {
        return json_encode([
            'rows'         => $rows,
            'info'         => $this->GetValue('StatusText'),
            'armed'        => (bool)$this->GetValue('ResetEnabled'),
            'selected'     => (int)$this->GetValue('SelectedModule'),
            'resetAllowed' => $this->ReadPropertyBoolean('VisuReset'),
            'armSeconds'   => self::ARM_SECONDS,
        ], JSON_UNESCAPED_UNICODE);
    }
}
