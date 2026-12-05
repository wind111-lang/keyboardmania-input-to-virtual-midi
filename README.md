# keyboardmania-input-to-virtual-midi
Keyboardmania 専用コントローラーの鍵盤を MIDI ノートに変換する PHP ツールです。macOS では CoreMIDI の仮想ソースを作成し、Windows では WinMM を通して選択した MIDI 出力ポートへ送信します。

## Target Device

このプロジェクトの利用には Keyboardmania 専用コントローラーが必要です。
HIDの製造元名（`Manufacturer`）が `KONAMI`、`ProductID` が `0x0010` のデバイスを検索します。
`--product-id` で製品IDを変更できます。`--vendor-id` を明示すると、製造元名の代わりに指定した数値のVendor IDで検索します。
対象の Keyboardmania 専用コントローラーがまだ認識されていない場合、入力読み取りはデバイスが認識されるまで待機します。

## セットアップ

- [macOS](#macos-セットアップ) ／ [macOSのトラブルシューティング](#macos-トラブルシューティング)
- [Windows](#windows-セットアップ) ／ [Windowsのトラブルシューティング](#windows-トラブルシューティング)

### macOS セットアップ

FFI を有効にした PHP 8.5 以降の CLI と Composer が必要です。コントローラーを USB でつなぎ、リポジトリのルートで次を実行します。

```sh
composer install
php run.php
```

起動中に CoreMIDI の仮想入力 `KeyboardMania Virtual MIDI` が作られます。GarageBand などの DAW でソフトウェア音源トラックを作り、MIDI 入力を選べる場合はこの名前を選びます。GarageBand ではソフトウェア音源トラックを選択して弾きます。

### Windows セットアップ

1. Windows 用の PHP 8.5 以降の CLI（x64 推奨）と Composer を用意し、両方を PATH に追加します。
2. PowerShell で `php --ini` を実行し、CLI が読み込む `php.ini` を確認します。設定ファイルが未作成なら、PHP フォルダーの `php.ini-development` を同じフォルダーに `php.ini` としてコピーします。次の設定を有効にします。相対パスで拡張を読めない場合は `extension_dir` に PHP の `ext` フォルダーの絶対パスを指定します。

   ```ini
   extension_dir = "ext"
   extension=ffi
   ```

3. リポジトリのルートを PowerShell で開き、`php --ri ffi` で FFI が有効なことを確認してから `composer install` を実行します。
4. コントローラーを USB でつなぎます。LMMS を使う場合は [LMMS の起動手順](#windows-で-lmms-のピアノを弾く)、別の DAW や既存の仮想ポートを使う場合は [手動接続](#windows-で-daw-に手動接続する)に進みます。


#### Windows で DAW に手動接続する

1. Windows MIDI Services のループバック設定が使える場合は、`KeyboardMania Virtual MIDI` という名前の Basic Loopback を作ります。A/B ペアを使う場合はアプリの送信先を A、DAW の入力を B にします。loopMIDI を使う場合は同名のポートを作成して起動したままにしてください。
2. `php run.php --list-midi-outputs` で Windows が公開している出力名を確認します。既定名なら `php run.php` で接続します。別名なら下の例のように一覧の名前を指定します。同名のポートが複数ある場合は、その時点の一覧の番号も指定できます（例 `--midi-source "#2"`）。
3. DAW で対応する MIDI 入力を有効にし、ソフト音源トラックの入力モニターをオンにします。最初にテストノートを送り、Ctrl+C で止めてから、鍵盤を離した状態で通常モードを起動してください。接続時の値を鍵盤の初期状態として読み取ります。

```powershell
php run.php --list-midi-outputs
php run.php --midi-source "KeyboardMania Virtual MIDI" --test-note C4
php run.php --midi-source "KeyboardMania Virtual MIDI"
```

ポート一覧にシンセサイザーしか表示されない場合は、先にループバックを作成してください。ポートの作成は Windows 側で行います。`--output json` と `--dump-hid` では MIDI ポートの準備は不要です。[Windows MIDI Loopback Setup](https://microsoft.github.io/MIDI/tools/midiloopbacksetup/) ／ [loopMIDI](https://www.tobias-erichsen.de/software/loopmidi.html)

#### Windows で LMMS のピアノを弾く

1. [LMMS 公式の Windows 64-bit 版](https://github.com/LMMS/lmms/releases/tag/v1.2.2) をインストールします。動作確認版は 1.2.2 です。上記の PHP・Composer の準備を済ませ、編集中の LMMS プロジェクトを保存して閉じます。
2. コントローラーを USB 接続し、鍵盤を離して、リポジトリ直下の **Start-KeyboardMania-LMMS.cmd** をダブルクリックします。Windows MIDI Services の A/B ループバックが使える環境では、初回またはサービス再起動後にポートを作成します。送信先は `KeyboardMania Send`、LMMS の入力は `KeyboardMania DAW`（チャンネル1）です。
3. LMMS が開いたらそのまま弾けます。初回設定が表示されたら MIDI インターフェースは **WinMM MIDI** を選んでください。終了は LMMS のウィンドウを閉じます。

音色には LMMS 付属のピアノサンプル `instruments/piano02.ogg` を使用します。リポジトリのテンプレートには、音源ファイルへの参照とトラック設定だけが入っています。手元のプロジェクトは初回に `.keyboardmania/KeyboardMania-Piano.mmp` に生成し、次回からは保存済みの曲を開きます。接続エラーは同じフォルダーの `bridge.log` で確認できます。

LMMS や PHP を別の場所に置いた場合はパスを指定できます。既存の loopMIDI ポート等を使う場合は送信先・受信元を指定してください。入力ポート名はプロジェクト作成時に設定するため、接続先を変える場合は新しい `-ProjectPath` を指定するか、既存トラックの MIDI 入力を変更します。

```powershell
.\Start-KeyboardMania-LMMS.cmd -LmmsExe "D:\Music\LMMS\lmms.exe" -PhpExe "D:\PHP\php.exe"
.\Start-KeyboardMania-LMMS.cmd -MidiOutPort "My Loop" -MidiInPort "My Loop" -ProjectPath ".\My-Piano.mmp"
```

## Structure

`src/Application` : CLI の引数処理と各部品の組み立てを担当します。

`src/Input` : HID device の検出、macOS / Windows の HID 入力の読み取り、raw HID dump を担当します。

`src/Mapping` : HID の button/axis event を note/control event に変換します。鍵盤割り当ては `config/keymap.json` で調整します。

`src/Output` : 変換後の event を JSON、MIDI、または両方に出力します。

`src/Contract` : output 実装が満たす interface を置いています。

## Usage
Keyboardmania 専用コントローラーの HID device を読み取り、macOS では `KeyboardMania Virtual MIDI` という名前の CoreMIDI source を作ります。Windows では同名の出力ポートを開きます。

```sh
php run.php
```

JSON eventとMIDIを同時に出力する場合:
```sh
php run.php --output both
```

MIDIを作らず、JSON eventだけを確認する場合:
```sh
php run.php --output json
```

出力は `--output json|midi|both`（短縮形 `-o`）で選択でき、既定は `midi` です。
`--output=both` の形式も使えます。

別のキー割り当てファイルや仮想MIDIソース名を指定する場合:
```sh
php run.php --output both --config ./my-keymap.json --midi-source "My Keyboard"
```

`--config`（短縮形 `-c`）の既定はプロジェクト内の `config/keymap.json`、
`--midi-source` の既定は `KeyboardMania Virtual MIDI` です。
`--config=PATH`、`--midi-source=NAME` の形式も使えます。

デバイスIDを明示する場合（10進数・16進数に対応）:
```sh
php run.php --vendor-id 0x0507 --product-id 0x0010
```

`--vendor-id=ID`、`--product-id=ID` の形式も使えます。

MIDI を出しながら HID raw event と変換後の event を確認したい場合:
```sh
php run.php --debug-events
```

`--debug-events` は各出力モードと併用できます。`both` でも変換後のJSON eventは重複出力しません。
`--test-note` は出力モードに関係なく MIDI へテスト音を送り、`--dump-hid` はMIDIを作らずHIDの生データだけを表示します。

HID input を使わず、MIDI でテストノートだけを送る場合:
```sh
php run.php --test-note C4
```

MIDI ポートを開かず、HID input の raw 値だけを確認する場合:
```sh
php run.php --dump-hid
```

押しっぱなし状態を1秒ごとの snapshot でも確認したい場合:
```sh
php run.php --dump-hid --dump-hid-snapshots
```

MIDI channel を指定する場合:
```sh
php run.php --midi-channel 1
```

起動すると `Press Ctrl+C to stop.` が表示されます。対象の Keyboardmania 専用コントローラーがまだ認識されていない場合は、デバイスが認識されるまで待機します。
音楽アプリ側では、macOS の場合は `KeyboardMania Virtual MIDI`、Windows の場合はループバックの受信側を選択してください。

## トラブルシューティング

### macOS トラブルシューティング

GarageBand では、ソフトウェア音源トラックを作って選択し、次のテストノートを送ります。テスト音は Ctrl+C で止められます。

```sh
php run.php --test-note C4
```

テストノートが鳴って実機だけ鳴らない場合は、`php run.php --debug-events` で `note_down` / `note_up` を確認します。何も出ない場合は、`php run.php --dump-hid --dump-hid-snapshots` を実行して鍵盤を押し、`hid_button_change` やスナップショットの `raw_value` が変わるか確認してください。HID の値が変わる場合は `config/keymap.json` の鍵盤割り当てを確認します。

### Windows トラブルシューティング

以下はリポジトリのルートにある PowerShell で実行します。MIDI のテストノートを手動で送る場合は、同じポートへ送信しているブリッジを先に停止します。専用ランチャーで起動した場合は LMMS を閉じてブリッジを止め、LMMS 単体で `.keyboardmania/KeyboardMania-Piano.mmp` を開き直すと、MIDI の受信だけを確認できます。

#### 1. PHP が起動しない

```powershell
Get-Command php, composer
php -v
php --ini
php --ri ffi
```

- PHP 8.5 未満や意図しない PHP が表示されたら、PATH を確認します。
- `Extension 'ffi' not present` や DLL 読み込みエラーが出たら、CLI が読む `php.ini` と `extension_dir`、`extension=ffi` を確認します。FFI が制限されているというエラーなら、`php -d ffi.enable=true run.php --list-midi-outputs` で設定が原因か切り分けられます。
- `vendor/autoload.php` が見つからなければ `composer install` を実行します。LMMS 起動スクリプトのブリッジ側エラーは `.keyboardmania/bridge.log` も確認してください。

#### 2. 仮想 MIDI ポートが見つからない

```powershell
php run.php --list-midi-outputs
```

- LMMS 起動スクリプトの既定は、送信側が `KeyboardMania Send`、LMMS の入力が `KeyboardMania DAW` です。手動で A/B ペアを用意した場合も、ツールを A の出力、DAW を B の入力につなぎます。Basic Loopback や loopMIDI は、対応する入出力を同じポート名で選びます。
- `Microsoft GS Wavetable Synth` しか表示されない場合、DAWへつなぐループバックは一覧にありません。[手動接続](#windows-で-daw-に手動接続する)に沿ってポートを作り、DAW を開き直してください。
- `MIDI output … unavailable` なら、一覧に出た送信側の名前を `--midi-source` に指定します。名前が重複する場合はその時点の `"#番号"` も使えます。ポートを開けない場合は、同じポートを開いている別の送信アプリを閉じて再試行します。

#### 3. DAW が鳴らない

受信側を DAW で有効にし、ツールから C4 を送ります。コントローラーを外した状態でも試せます。手動で別名のポートを作った場合は、コマンドの送信先を置き換えてください。

```powershell
php run.php --midi-source "KeyboardMania Send" --midi-channel 1 --test-note C4
```

- MIDI の反応がなければ、送信側と受信側の組み合わせ、DAW の入力、チャンネルを確認します。LMMS では設定の MIDI インターフェースで **WinMM MIDI** を使い、楽器トラックの MIDI 入力に `KeyboardMania DAW`、チャンネル **1** を指定します。設定を変えたら LMMS を開き直します。
- MIDI の反応はあるのに無音なら、ソフト音源がロードされているか、トラックがミュートされていないか、DAW のオーディオ出力先を確認します。LMMS では楽器ウィンドウの画面上の鍵盤をクリックすれば、MIDI 入力と独立に発音を確認できます。DAW に入力モニターの設定がある場合はオンにします。

#### 4. テストノートは鳴るが実機だけ鳴らない

テストノートを Ctrl+C で止め、鍵盤を離してから次を実行します。

```powershell
php run.php --dump-hid --dump-hid-snapshots
php run.php --output json
```

- それぞれ別に実行し、Ctrl+C で止めて切り替えます。1つ目で鍵盤の `hid_button_change`、2つ目で変換後の `note_down` / `note_up` を確認します。どちらも仮想 MIDI ポートなしで実行できます。
- `Waiting for the KeyboardMania controller` のままなら、USB を挿し直してデバイス マネージャーを確認します。デバイスのハードウェア ID が `VID_0507&PID_0010` の場合は、製造元文字列による照合を数値 ID に切り替えて `php run.php --dump-hid --vendor-id 0x0507 --product-id 0x0010` を試せます。
- HID 値が変わるのにノートが出ない、または違う音が出る場合は、ログに出た `button` 番号と `config/keymap.json` の `keys` を照合してください。鍵盤の反応が反転する場合は、すべての鍵盤を離してから起動し直してください。接続時の状態を基準に押す・離すを判定します。
