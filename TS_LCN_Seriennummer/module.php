<?php

declare(strict_types=1);

class TS_LCN_Seriennummer extends IPSModule
{
    private const LCN_MODULE_GUID = '{0E31FED6-E465-4621-95D4-AAF2683C41EC}'; // LCN Module
    private const CLIENT_SOCKET   = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}'; // Client Socket

    // Telegramm: =M000161.SN0D0816772301FW010101HW011
    private const TELEGRAM = '/=M(\d{3})(\d{3})\.SN([0-9A-F]{12})FW([0-9A-F]{6})HW(\d{3})/';

    public function Create()
    {
        parent::Create();

        $this->ConnectParent(self::CLIENT_SOCKET);

        $this->RegisterPropertyInteger('Segment', 0);
        $this->RegisterPropertyString('Exclude', '');
        $this->RegisterPropertyInteger('QueryPauseMs', 300);
        $this->RegisterPropertyInteger('ResetPauseSec', 2);
        $this->RegisterPropertyInteger('MaxAgeMin', 10);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterVariableString('LastReport', 'Letzter Reset-Bericht', '', 1000);
        $this->SetBuffer('RX', '');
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
                $sn    = $this->hexToDec($m[3]);

                $this->RegisterVariableString($ident, $ident, '', 10);
                $this->SetValue($ident, $sn);
                $this->SendDebug('SN', sprintf('%s = %s (FW %s, HW %s)', $ident, $sn, $m[4], $m[5]), 0);
            }
            $buf = preg_replace(self::TELEGRAM, '', $buf);
        }

        // Nur einen kurzen Rest fuer angefangene Telegramme behalten
        $this->SetBuffer('RX', substr((string)$buf, -128));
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

    // Zuletzt empfangene SN (18 Stellen dezimal) oder '' wenn unbekannt
    public function GetSerial(int $Module): string
    {
        $ident = sprintf('M%03d%03dSN', $this->ReadPropertyInteger('Segment'), $Module);
        $vid   = @$this->GetIDForIdent($ident);
        return $vid ? (string)$this->GetValue($ident) : '';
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
    // Intern
    // ---------------------------------------------------------------
    private function hexToDec(string $hex): string
    {
        $r = '';
        foreach (str_split($hex, 2) as $byte) {
            $r .= sprintf('%03d', hexdec($byte));
        }
        return $r;
    }

    // [Modulnummer => InstanzID] aller LCN-Module im eingestellten Segment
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
            if (!preg_match('/^\d{18}$/', $sn)) {
                $problems[] = "Modul $modul: SN ungueltig ('$sn')";
                continue;
            }
            if ($age > $maxAge) {
                $problems[] = "Modul $modul: SN zu alt (" . round($age / 60) . ' min), SN neu abfragen';
                continue;
            }
            $targets[$modul] = ['id' => $instanceID, 'sn' => $sn];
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
            $out .= sprintf("  Modul %3d | Instanz %5d | SN %s\n", $modul, $t['id'], $t['sn']);
        }
        if ($problems) {
            $out .= "\nUebersprungen:\n  " . implode("\n  ", $problems) . "\n";
        }

        if (!$Execute) {
            return $out . "\nVORSCHAU: es wurde nichts gesendet.\n";
        }

        $sem = 'TSSN_Reset_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 1000)) {
            return "Es laeuft bereits ein Reset.\n";
        }

        $ok   = 0;
        $fail = [];
        try {
            foreach ($targets as $modul => $t) {
                // X3: Modul per SN (6 Bytes dezimal) in den Programmiermodus versetzen.
                // Schlaegt das fehl, wird kein Reset gesendet.
                if (!LCN_SendCommand($t['id'], 'X3', '120' . $t['sn'])) {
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
        return $out;
    }
}
