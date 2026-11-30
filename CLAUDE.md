# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## プロジェクト概要

bcmath_compatは、PHP 8.1+向けのbcmath拡張機能のポリフィルライブラリです。bcmath拡張機能がインストールされていない環境でも、bcmath関数を使用できるようにします。

## 開発コマンド

### テスト実行
```bash
# 全テストを実行
composer test
# または
vendor/bin/phpunit

# 特定のテストを実行
vendor/bin/phpunit tests/BCMathTest.php
```

### コードスタイルチェック
```bash
# スタイルチェック
composer check-style
# または
vendor/bin/phpcs src tests

# スタイル自動修正
composer fix-style
# または
vendor/bin/phpcbf src tests
```

### 依存関係のインストール
```bash
composer install
```

## アーキテクチャ

### 主要コンポーネント

1. **lib/bcmath.php**: bcmath関数のポリフィル実装。各bcmath関数（bcadd、bcmul等）をBCMathクラスのメソッドにデリゲートする。

2. **src/BCMath.php**: bcmath関数の実際の計算ロジックを実装。スケール（小数点以下の桁数）の管理も行う。加減算と比較は、GMP の有無によらず桁の文字列のまま計算する (`addDigits()` など)。それ以外の大きい数の演算 (乗除算・平方根・累乗・累乗剰余) は、ext-gmp があれば `gmp_*` を直接呼び、無ければ下の 2 クラスで計算する。テストとベンチマークでは `BCMath::useGmp(false)` (`@internal`) で GMP を使わない経路に切り替える (GMP は実行中に外せないため)。

3. **src/DecimalLimbs.php** (`@internal`): GMP が無いときの乗除算・平方根・累乗・累乗剰余を、10^9 進 (32bit PHP は 10^4 進) の limb で計算する。

4. **src/OpenSslPowmod.php** (`@internal`): GMP が無いときの `bcpowmod()` を、ext-openssl のパディングなしの RSA 暗号化で計算する。BCMath が使うのは法が 11 桁 (`OPENSSL_POWMOD_MIN_DIGITS`) 以上のときだけで、それより小さい法は DecimalLimbs で計算する (3,037,000,499 以下、32bit PHP では 46,340 以下は `int` で)。OpenSSL が受け付けない法 (偶数、16384 ビット超) や失敗時は null を返し、DecimalLimbs に回す。

5. **tests/BCMathTest.php**: 各bcmath関数の動作を検証するユニットテスト。

### 依存関係

- 実行時の依存パッケージは無い。ext-gmp と ext-openssl は任意 (`suggest`) で、あれば大きい数が速くなる。2.0 で phpseclib への依存をやめた (#127)
- **PHPUnit**: テストフレームワーク（開発時のみ）
- **PHP_CodeSniffer**: コードスタイルチェック（開発時のみ）

### 重要な実装詳細

- bcscale()関数の実装はPHP 7.3+の動作に準拠
- エラーハンドリングはPHPバージョンに応じて適切なエラークラス（Error、ArithmeticError、DivisionByZeroError等）を使用
- PSR-2コーディング標準に準拠

## 開発ルール

- Pull Request がマージされたら関連する issues を更新してください
