# keyboardmania-input-to-virtual-midi
Keyboardmania 専用コントローラーの鍵盤を MIDI ノートに変換する PHP ツールです。macOS では CoreMIDI の仮想ソースを作成し、Windows では WinMM を通して選択した MIDI 出力ポートへ送信します。

## Target Device

このプロジェクトの利用には Keyboardmania 専用コントローラーが必要です。
HIDの製造元名（`Manufacturer`）が `KONAMI`、`ProductID` が `0x0010` のデバイスを検索します。
`--product-id` で製品IDを変更できます。`--vendor-id` を明示すると、製造元名の代わりに指定した数値のVendor IDで検索します。
対象の Keyboardmania 専用コントローラーがまだ認識されていない場合、入力読み取りはデバイスが認識されるまで待機します。

## Setup
macOS または Windows と、FFI を有効にした PHP 8.5 以降の CLI、Composer が必要です。Windows では公式 x64 版 PHP の `php.ini` で `extension_dir = "ext"` と `extension=ffi` を有効にしてください。

```sh
composer install
```

### Windows で DAW に接続する

1. Windows MIDI Services のループバック設定が使える場合は、`KeyboardMania Virtual MIDI` という名前の Basic Loopback を作ります。A/B ペアを使う場合はアプリの送信先を A、DAW の入力を B にします。loopMIDI を使う場合は同名のポートを作成して起動したままにしてください。
2. `php run.php --list-midi-outputs` で Windows が公開している出力名を確認します。既定名なら `php run.php` で接続します。別名なら下の例のように一覧の名前を指定します。同名のポートが複数ある場合は、その時点の一覧の番号も指定できます（例 `--midi-source "#2"`）。
3. DAW で対応する MIDI 入力を有効にし、ソフト音源トラックの入力モニターをオンにします。最初にテストノートを送り、Ctrl+C で止めてから、鍵盤を離した状態で通常モードを起動してください。接続時の値を鍵盤の初期状態として読み取ります。

```powershell
php run.php --list-midi-outputs
php run.php --midi-source "KeyboardMania Virtual MIDI" --test-note C4
php run.php --midi-source "KeyboardMania Virtual MIDI"
```

ポート一覧にシンセサイザーしか表示されない場合は、先にループバックを作成してください。ポートの作成は Windows 側で行います。`--output json` と `--dump-hid` では MIDI ポートの準備は不要です。[Windows MIDI Loopback Setup](https://microsoft.github.io/MIDI/tools/midiloopbacksetup/) ／ [loopMIDI](https://www.tobias-erichsen.de/software/loopmidi.html)

### Windows で LMMS のピアノを弾く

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

## Troubleshooting

GarageBand で音が鳴らない場合は、まず次のコマンドで CoreMIDI だけを確認してください。

```sh
php run.php --test-note C4
```

GarageBand 側ではソフトウェア音源トラックを作成し、そのトラックを選択した状態にします。`php run.php --test-note C4` で音が鳴れば、CoreMIDI と GarageBand の設定は通っています。
テストノートは鳴るのに Keyboardmania controller で鳴らない場合は、次のコマンドで HID input が変化しているか、さらに `note_down` / `note_up` に変換されているか確認してください。MIDI 送信は通常どおり行います。
```sh
php run.php --debug-events
```

`--debug-events` で何も出ない場合は、変換前の HID raw 値を見ます。
```sh
php run.php --dump-hid
```

鍵盤を押しても `hid_button_change` が出ない場合は、鍵盤を押したまま1秒ごとの `hid_snapshot` を確認してください。
```sh
php run.php --dump-hid --dump-hid-snapshots
```

snapshot 内の `raw_value` が変わっていれば keymap/変換側、変わっていなければ HID の読み取り側を見直します。
