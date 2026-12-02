"""檢查「這台電腦」能不能做展示。只讀取、不修改任何東西（不動資料庫內容）。

用法：雙擊同資料夾的「雙擊_0_檢查這台電腦.bat」，或執行 python tools/demo/check.py。
"""
import json
import os
import shutil
import socket
import subprocess
import sys
from pathlib import Path

sys.stdout.reconfigure(encoding='utf-8')
ROOT = Path(__file__).resolve().parents[2]
PORT = int(os.environ.get('DEMO_PORT', '8000'))
EXTENSIONS = ['pdo_mysql', 'mbstring', 'openssl', 'fileinfo', 'gd', 'zip', 'curl']
problems = []


def report(ok, title, fix=''):
    print(f'{"[OK]" if ok else "[缺]"} {title}')
    if not ok:
        problems.append(title)
        if fix:
            print('      怎麼辦：' + fix)


def run(cmd, timeout=60):
    try:
        return subprocess.run(cmd, cwd=ROOT, capture_output=True, text=True, encoding='utf-8', errors='replace', timeout=timeout)
    except (OSError, subprocess.TimeoutExpired):
        return None


def check_project():
    ok = (ROOT / 'artisan').is_file()
    report(ok, f'專案資料夾：{ROOT}', '這個檔案要放在專案資料夾裡的 tools\demo 底下（專案資料夾要有 artisan）。')
    return ok


def check_code():
    if not (ROOT / '.git').exists() or not shutil.which('git'):
        report(False, '無法確認程式版本（沒有 git）', '用 git clone 下載專案，不要用「下載 ZIP」。')
        return
    branch = run(['git', 'rev-parse', '--abbrev-ref', 'HEAD']).stdout.strip()
    head = run(['git', 'log', '-1', '--format=%h %s']).stdout.strip()
    report(branch == 'integrate/all', f'分支：{branch}', '執行：git switch integrate/all')
    fetched = run(['git', 'fetch', '-q'], timeout=30)
    if fetched is None or fetched.returncode != 0:
        print(f'[注意] 連不到 GitHub，無法確認是不是最新版。目前版本：{head}')
        return
    behind = run(['git', 'rev-list', '--count', 'HEAD..origin/integrate/all']).stdout.strip()
    report(behind == '0', f'程式版本：{head}' + ('（最新）' if behind == '0' else f'（落後 {behind} 個修改）'), '執行：git pull')


def check_php():
    if not shutil.which('php'):
        report(False, '找不到 PHP', '安裝 PHP 8.4，並把它的資料夾加到 PATH。')
        return False
    code = 'echo json_encode([PHP_VERSION, php_ini_loaded_file(), array_values(array_filter(' + \
        json.dumps(EXTENSIONS) + ', fn($e) => !extension_loaded($e)))]);'
    result = run(['php', '-r', code])
    try:
        version, ini, missing = json.loads(result.stdout[result.stdout.index('['):])
    except (AttributeError, ValueError):
        report(False, 'PHP 無法執行', '在命令列輸入 php -v 看錯誤訊息。')
        return False
    new_enough = tuple(int(x) for x in version.split('.')[:2]) >= (8, 4)
    report(new_enough, f'PHP 版本 {version}', '需要 PHP 8.4。')
    where = ini or '（沒有 php.ini：把 PHP 資料夾裡的 php.ini-development 複製成 php.ini）'
    report(not missing, 'PHP 擴充功能' + (f'缺少：{", ".join(missing)}' if missing else '齊全'),
           f'打開 {where}，把 ;extension=名稱 前面的分號拿掉；也要有 extension_dir = "ext"。')
    cgi = Path(shutil.which('php')).with_name('php-cgi.exe' if os.name == 'nt' else 'php-cgi')
    report(cgi.is_file() or bool(shutil.which('php-cgi')), 'php-cgi（展示用網站需要）', '重新下載完整的 PHP 壓縮檔。')
    return new_enough and not missing


def check_packages():
    installed_file = ROOT / 'vendor' / 'composer' / 'installed.json'
    if not installed_file.is_file() or not (ROOT / 'vendor' / 'autoload.php').is_file():
        report(False, '套件還沒安裝', '在專案資料夾執行：composer install')
        return False
    lock = json.loads((ROOT / 'composer.lock').read_text(encoding='utf-8'))
    installed = json.loads(installed_file.read_text(encoding='utf-8'))
    have = {p['name']: p['version'] for p in installed.get('packages', installed)}
    different = [p['name'] for p in lock['packages'] if have.get(p['name']) != p['version']]
    report(not different, '套件版本' + (f'和程式不一致（{len(different)} 個）' if different else '一致'), '在專案資料夾執行：composer install')
    return not different


def check_env():
    env_file = ROOT / '.env'
    if not env_file.is_file():
        report(False, '沒有 .env 設定檔', '把 .env.example 複製成 .env，填 DB_PASSWORD，再執行 php artisan key:generate')
        return False
    text = env_file.read_text(encoding='utf-8', errors='replace')
    has_key = any(line.startswith('APP_KEY=') and len(line.strip()) > len('APP_KEY=') for line in text.splitlines())
    report(has_key, '.env 的 APP_KEY', '執行：php artisan key:generate')
    cached = (ROOT / 'bootstrap' / 'cache' / 'config.php').exists()
    report(not cached, '沒有設定快取', '執行：php artisan config:clear')
    return has_key


def check_mysql():
    code = ("require 'vendor/autoload.php'; $e = Dotenv\\Dotenv::createImmutable(getcwd()); $e->safeLoad();"
            "try { new PDO('mysql:host='.($_ENV['DB_HOST'] ?? '127.0.0.1').';port='.($_ENV['DB_PORT'] ?? '3306'),"
            "$_ENV['DB_USERNAME'] ?? 'root', $_ENV['DB_PASSWORD'] ?? ''); echo 'CONNECTED'; }"
            "catch (Throwable $x) { echo 'FAIL ', $x->getCode(); }")
    result = run(['php', '-r', code])
    out = result.stdout if result else ''
    if 'CONNECTED' in out:
        report(True, 'MySQL 連得上')
    elif '1045' in out:
        report(False, 'MySQL 密碼不對', '打開 .env，把 DB_PASSWORD 改成這台電腦的 MySQL 密碼。')
    else:
        report(False, 'MySQL 連不上', '確認 MySQL 8.4 已安裝，而且服務正在執行（工作管理員 → 服務 → MySQL）。')


def check_browser_and_port():
    paths = [r'C:\Program Files\Google\Chrome\Application\chrome.exe',
             r'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe']
    report(any(os.path.isfile(p) for p in paths) or bool(shutil.which('chrome')), 'Chrome 或 Edge 瀏覽器', '安裝 Google Chrome。')
    with socket.socket() as sock:
        busy = sock.connect_ex(('127.0.0.1', PORT)) == 0
    report(not busy, f'連接埠 {PORT} 沒有被占用', '關掉其他正在跑網站的黑色視窗。')


if __name__ == '__main__':
    print('檢查這台電腦能不能展示\n')
    if check_project():
        check_code()
        php_ok = check_php()
        packages_ok = php_ok and check_packages()
        env_ok = check_env()
        if packages_ok and env_ok:
            check_mysql()
        else:
            print('[略過] MySQL 連線（要先處理上面缺的項目）')
        check_browser_and_port()
    print()
    if problems:
        print(f'還有 {len(problems)} 項要處理。處理完再檢查一次。')
        sys.exit(1)
    print('全部通過。接著雙擊「雙擊_A_重設展示資料」，再雙擊「雙擊_B_開啟展示」。')
