"""上台展示用：用「獨立的展示資料庫」重設資料、啟動網站。不會碰平常的資料庫。

用法（一般直接雙擊同資料夾的兩個 .bat）：
  python demo.py reset                  清空展示資料庫、重新放入示範資料
  python demo.py start                  啟動展示網站，並開四個瀏覽器視窗
  python demo.py start --no-windows     只啟動網站
"""
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import threading
import time
import urllib.request
from pathlib import Path

sys.stdout.reconfigure(encoding='utf-8')
ROOT = Path(__file__).resolve().parents[2]
DB = os.environ.get('DEMO_DB', 'school_demo_e2e')   # 名稱一定要以 _e2e 結尾（tests/e2e/db.php 的保護規則）
PORT = int(os.environ.get('DEMO_PORT', '8000'))
BASE = f'http://127.0.0.1:{PORT}'
ENV = dict(os.environ, DB_DATABASE=DB, APP_ENV='local', APP_DEBUG='false', APP_URL=BASE, APP_LOCALE='zh_TW',
           MAIL_MAILER='log', SESSION_LIFETIME='480',
           FEATURE_AI_MAINTENANCE='true')   # 簡報有介紹 AI，展示時打開（系統預設是隱藏的）；不想顯示就刪掉這一行
ACCOUNTS = ['teacher', 'it_manager', 'repairer', 'admin']


def stop(message):
    print('\n[停止] ' + message)
    sys.exit(1)


def run(cmd):
    return subprocess.run(cmd, cwd=ROOT, env=ENV, capture_output=True, text=True, encoding='utf-8', errors='replace')


def php(code):
    return run(['php', 'artisan', 'tinker', '--execute=' + code]).stdout.strip()


def check_safety():
    """重設會清空資料庫，所以先確認 Laravel 真的連到展示庫，不是平常的資料庫。"""
    if not DB.endswith('_e2e'):
        stop('展示資料庫名稱必須以 _e2e 結尾。')
    if (ROOT / 'bootstrap' / 'cache' / 'config.php').exists():
        stop('專案有設定快取，請先在專案資料夾執行：php artisan config:clear')
    for line in (ROOT / '.env').read_text(encoding='utf-8').splitlines():
        if line.strip() == f'DB_DATABASE={DB}':
            stop('展示資料庫和 .env 的資料庫同名，拒絕執行。')


def reset():
    check_safety()
    print('1/3 建立展示資料庫 ' + DB)
    result = run(['php', 'tests/e2e/db.php', 'create', DB])
    if result.returncode != 0:
        stop('建立資料庫失敗。請確認 MySQL 有在執行（服務名稱 MySQL84）。\n' + (result.stderr or result.stdout)[-600:])
    current = php('echo DB::connection()->getDatabaseName();')
    if current.splitlines()[-1:] != [DB]:
        stop(f'Laravel 目前連到的不是展示資料庫（讀到：{current!r}），為了安全不清空任何東西。')
    print('2/3 放入示範資料（約 30 秒）')
    result = run(['php', 'artisan', 'migrate:fresh', '--seed', '--force'])
    if result.returncode != 0:
        stop('放入示範資料失敗：\n' + (result.stdout + result.stderr)[-800:])
    print('3/3 完成。接著雙擊「雙擊_B_開啟展示」。')


def port_in_use():
    with socket.socket() as sock:
        return sock.connect_ex(('127.0.0.1', PORT)) == 0


def open_windows():
    for _ in range(60):
        try:
            urllib.request.urlopen(BASE + '/login', timeout=3)
            break
        except Exception:
            time.sleep(0.5)
    else:
        print('網站沒有回應，請關掉視窗再開一次。')
        return
    browser = next((p for p in (r'C:\Program Files\Google\Chrome\Application\chrome.exe',
                                r'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe') if os.path.isfile(p)), shutil.which('chrome'))
    if not browser:
        print('找不到瀏覽器，請自己開 ' + BASE)
        return
    # 每個帳號用自己的瀏覽器設定資料夾，四個身分可以同時登入、互不影響。
    for name in ACCOUNTS:
        profile = os.path.join(tempfile.gettempdir(), 'school_demo_profiles', name)
        subprocess.Popen([browser, f'--user-data-dir={profile}', '--no-first-run', '--no-default-browser-check', '--new-window', BASE + '/login'])
        time.sleep(1.5)
    print('\n已開四個視窗，請依序登入：' + '、'.join(ACCOUNTS))


def start(windows):
    check_safety()
    count = php('try { echo App\\Models\\User::count(); } catch (\\Throwable $e) { echo "x"; }').splitlines()[-1:]
    if not count or not count[0].isdigit() or int(count[0]) == 0:
        stop('展示資料庫還沒準備好（或 MySQL 沒開）。請先雙擊「雙擊_A_重設展示資料」。')
    if port_in_use():
        stop(f'{PORT} 這個連接埠已經有網站在跑。請關掉其他執行網站的黑色視窗，再試一次。')
    print('網站啟動中。展示期間這個黑色視窗不要關。')
    if windows:
        threading.Thread(target=open_windows, daemon=True).start()
    try:
        subprocess.run([sys.executable, str(ROOT / 'tools' / 'stable-server.py'), '--port', str(PORT)], cwd=ROOT, env=ENV)
    except KeyboardInterrupt:
        print('\n已結束。')


if __name__ == '__main__':
    action = sys.argv[1] if len(sys.argv) > 1 else ''
    if action == 'reset':
        reset()
    elif action == 'start':
        start('--no-windows' not in sys.argv)
    else:
        print(__doc__)
