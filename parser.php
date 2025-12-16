<?php
require_once 'includes/admin_auth.php';
$admin = AdminAuth::requireAdmin();

$db = Database::getInstance();

// Создаем таблицу parser_logs если не существует
$db->query("
    CREATE TABLE IF NOT EXISTS parser_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        category VARCHAR(100) NOT NULL,
        items_found INT DEFAULT 0,
        items_added INT DEFAULT 0,
        items_updated INT DEFAULT 0,
        errors TEXT,
        status ENUM('pending', 'running', 'completed', 'failed') DEFAULT 'pending',
        started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        completed_at TIMESTAMP NULL,
        duration_seconds INT DEFAULT 0,
        INDEX idx_status (status),
        INDEX idx_category (category),
        INDEX idx_started_at (started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Получаем последние запуски парсера
$last_runs = $db->fetchAll("
    SELECT * FROM parser_logs 
    ORDER BY started_at DESC 
    LIMIT 10
");

// Категории для парсинга
$categories = [
    'weapon' => ['name' => 'Оружие', 'url' => 'https://stalcraft.wiki/items/weapon'],
    'armor' => ['name' => 'Броня', 'url' => 'https://stalcraft.wiki/items/armor'],
    'artefacts' => ['name' => 'Артефакты', 'url' => 'https://stalcraft.wiki/items/artefacts'],
    'attachments' => ['name' => 'Обвесы', 'url' => 'https://stalcraft.wiki/items/attachments'],
    'devices' => ['name' => 'Устройства', 'url' => 'https://stalcraft.wiki/items/devices'],
    'containers' => ['name' => 'Контейнеры', 'url' => 'https://stalcraft.wiki/items/containers'],
    'backpacks' => ['name' => 'Рюкзаки', 'url' => 'https://stalcraft.wiki/items/backpacks'],
    'other' => ['name' => 'Прочее', 'url' => 'https://stalcraft.wiki/items/other']
];

// Симуляция парсинга (для демонстрации)
if (isset($_SESSION['parser_simulation'])) {
    // Обновляем последний лог как завершенный
    $last_log = $db->fetchOne("SELECT id FROM parser_logs ORDER BY id DESC LIMIT 1");
    if ($last_log) {
        $db->query("
            UPDATE parser_logs 
            SET status = 'completed', 
                items_found = 15, 
                items_added = 8, 
                items_updated = 3,
                completed_at = NOW(),
                duration_seconds = 45
            WHERE id = ?
        ", [$last_log['id']]);
    }
    unset($_SESSION['parser_simulation']);
}

// Обработка запуска парсера
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($action === 'start_parser') {
        $selected_categories = $_POST['categories'] ?? [];
        
        if (empty($selected_categories)) {
            $_SESSION['parser_error'] = 'Выберите хотя бы одну категорию';
        } else {
            // Сохраняем задачу парсинга
            foreach ($selected_categories as $category) {
                if (isset($categories[$category])) {
                    $db->query("
                        INSERT INTO parser_logs (category, status) 
                        VALUES (?, 'pending')
                    ", [$categories[$category]['name']]);
                }
            }
            
            $_SESSION['parser_message'] = 'Парсер поставлен в очередь. Проверьте логи через несколько минут.';
            
            // Редирект для предотвращения повторной отправки
            header('Location: parser.php');
            exit();
        }
    } elseif ($action === 'test_parser') {
        // Тестовый запуск
        $db->query("
            INSERT INTO parser_logs (category, status, items_found, items_added, items_updated, completed_at, duration_seconds) 
            VALUES ('Тестовый запуск', 'completed', 25, 12, 8, NOW(), 30)
        ");
        $_SESSION['parser_message'] = 'Тестовый запуск парсера выполнен успешно';
        header('Location: parser.php');
        exit();
    } elseif ($action === 'clear_logs') {
        $db->query("DELETE FROM parser_logs");
        $_SESSION['parser_message'] = 'Логи парсера очищены';
        header('Location: parser.php');
        exit();
    }
}

// Получаем статистику
$stats = $db->fetchOne("
    SELECT 
        COUNT(*) as total_runs,
        SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed_runs,
        SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed_runs,
        SUM(items_found) as total_items_found,
        SUM(items_added) as total_items_added,
        SUM(items_updated) as total_items_updated
    FROM parser_logs
");

// Сообщения
$parser_message = $_SESSION['parser_message'] ?? '';
$parser_error = $_SESSION['parser_error'] ?? '';
unset($_SESSION['parser_message'], $_SESSION['parser_error']);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Парсер базы товаров - Админ-панель</title>
    <link rel="stylesheet" href="css/admin.css">
    <style>
        .parser-controls {
            background: var(--bg-card);
            border-radius: 12px;
            padding: 25px;
            margin-bottom: 30px;
            border: 1px solid var(--border);
        }
        
        .categories-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
            gap: 15px;
            margin: 20px 0;
        }
        
        .category-checkbox {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 15px;
            background: var(--bg-secondary);
            border: 1px solid var(--border);
            border-radius: 8px;
            cursor: pointer;
            transition: all 0.2s;
        }
        
        .category-checkbox:hover {
            background: var(--hover);
            border-color: var(--admin-accent);
        }
        
        .category-checkbox input[type="checkbox"] {
            accent-color: var(--admin-accent);
        }
        
        .category-checkbox label {
            cursor: pointer;
            flex: 1;
            font-weight: 500;
        }
        
        .parser-actions {
            display: flex;
            gap: 15px;
            margin-top: 25px;
            flex-wrap: wrap;
        }
        
        .status-badge {
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 500;
            display: inline-block;
        }
        
        .status-pending { background: rgba(210, 153, 34, 0.2); color: var(--warning); }
        .status-running { background: rgba(88, 166, 255, 0.2); color: var(--accent); }
        .status-completed { background: rgba(35, 134, 54, 0.2); color: var(--success); }
        .status-failed { background: rgba(248, 81, 73, 0.2); color: var(--danger); }
        
        .log-item {
            padding: 15px;
            background: var(--bg-secondary);
            border-radius: 8px;
            margin-bottom: 10px;
            border-left: 4px solid var(--border);
            transition: all 0.2s;
        }
        
        .log-item.completed { border-left-color: var(--success); }
        .log-item.failed { border-left-color: var(--danger); }
        .log-item.running { border-left-color: var(--accent); }
        .log-item.pending { border-left-color: var(--warning); }
        
        .log-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
        }
        
        .log-stats {
            display: flex;
            gap: 15px;
            font-size: 0.9rem;
            color: var(--text-secondary);
            flex-wrap: wrap;
        }
        
        .log-stats span {
            background: rgba(255, 255, 255, 0.05);
            padding: 4px 8px;
            border-radius: 4px;
        }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 15px;
            margin-bottom: 30px;
        }
        
        .stat-card {
            background: var(--bg-card);
            border-radius: 8px;
            padding: 15px;
            text-align: center;
            border: 1px solid var(--border);
        }
        
        .stat-icon {
            font-size: 1.5rem;
            margin-bottom: 10px;
        }
        
        .stat-number {
            font-size: 1.8rem;
            font-weight: bold;
            color: var(--admin-accent);
            margin-bottom: 5px;
        }
        
        .stat-label {
            font-size: 0.85rem;
            color: var(--text-secondary);
        }
    </style>
</head>
<body>
    <div class="admin-container">
        <aside class="sidebar">
            <div class="sidebar-header">
                <h1>⚡ Admin</h1>
                <div class="admin-info">
                    <?= htmlspecialchars($admin['username']) ?>
                </div>
            </div>
            <nav class="sidebar-nav">
                <?php 
                $menu = AdminAuth::getAdminMenu();
                $current_page = basename($_SERVER['PHP_SELF']);
                ?>
                <?php foreach ($menu as $key => $item): ?>
                <a href="<?= $item['url'] ?>" 
                   class="nav-item <?= $current_page == $item['url'] ? 'active' : '' ?>">
                    <span class="icon"><?= $item['icon'] ?></span>
                    <span><?= $item['title'] ?></span>
                </a>
                <?php endforeach; ?>
            </nav>
        </aside>
        
        <main class="main-content">
            <div class="header">
                <h2>🤖 Парсер базы товаров</h2>
            </div>
            
            <!-- Сообщения -->
            <?php if ($parser_message): ?>
            <div class="message success" style="margin-bottom: 20px;">
                ✅ <?= htmlspecialchars($parser_message) ?>
            </div>
            <?php endif; ?>
            
            <?php if ($parser_error): ?>
            <div class="message error" style="margin-bottom: 20px;">
                ❌ <?= htmlspecialchars($parser_error) ?>
            </div>
            <?php endif; ?>
            
            <!-- Статистика -->
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-icon">🤖</div>
                    <div class="stat-number"><?= $stats['total_runs'] ?? 0 ?></div>
                    <div class="stat-label">Всего запусков</div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon">✅</div>
                    <div class="stat-number"><?= $stats['completed_runs'] ?? 0 ?></div>
                    <div class="stat-label">Успешных</div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon">❌</div>
                    <div class="stat-number"><?= $stats['failed_runs'] ?? 0 ?></div>
                    <div class="stat-label">Ошибок</div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon">📦</div>
                    <div class="stat-number"><?= $stats['total_items_added'] ?? 0 ?></div>
                    <div class="stat-label">Добавлено</div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon">🔄</div>
                    <div class="stat-number"><?= $stats['total_items_updated'] ?? 0 ?></div>
                    <div class="stat-label">Обновлено</div>
                </div>
            </div>
            
            <!-- Управление парсером -->
            <div class="parser-controls">
                <h3 style="margin-bottom: 20px;">⚙️ Запуск парсера</h3>
                
                <form method="POST">
                    <input type="hidden" name="action" value="start_parser">
                    
                    <p style="margin-bottom: 15px; color: var(--text-secondary);">
                        Выберите категории для парсинга с Stalcraft Wiki:
                    </p>
                    
                    <div class="categories-grid">
                        <?php foreach ($categories as $key => $category): ?>
                        <div class="category-checkbox">
                            <input type="checkbox" id="cat_<?= $key ?>" name="categories[]" value="<?= $key ?>">
                            <label for="cat_<?= $key ?>"><?= $category['name'] ?></label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    
                    <div style="margin-top: 20px;">
                        <label style="display: flex; align-items: center; gap: 10px; cursor: pointer;">
                            <input type="checkbox" name="select_all" id="select_all" onclick="toggleAllCategories(this)">
                            <span>Выбрать все категории</span>
                        </label>
                    </div>
                    
                    <div class="parser-actions">
                        <button type="submit" class="btn btn-primary">
                            🚀 Запустить парсер
                        </button>
                        
                        <button type="submit" name="action" value="test_parser" class="btn btn-secondary">
                            🧪 Тестовый запуск
                        </button>
                        
                        <a href="items.php" class="btn btn-secondary">
                            📦 Управление предметами
                        </a>
                        
                        <button type="submit" name="action" value="clear_logs" 
                                class="btn btn-danger" 
                                onclick="return confirm('Очистить все логи парсера?')">
                            🗑️ Очистить логи
                        </button>
                    </div>
                </form>
            </div>
            
            <!-- Последние запуски -->
            <div class="section">
                <div class="section-header">
                    <h3>📋 История запусков</h3>
                    <a href="parser_logs.php" class="btn btn-secondary">Все логи →</a>
                </div>
                
                <?php if (!empty($last_runs)): ?>
                    <?php foreach ($last_runs as $log): ?>
                    <div class="log-item <?= $log['status'] ?>">
                        <div class="log-header">
                            <div>
                                <strong><?= htmlspecialchars($log['category']) ?></strong>
                                <span class="status-badge status-<?= $log['status'] ?>" style="margin-left: 10px;">
                                    <?= $log['status'] ?>
                                </span>
                            </div>
                            <div style="color: var(--text-secondary); font-size: 0.9rem;">
                                <?= $log['started_at'] ? substr($log['started_at'], 0, 16) : '' ?>
                                <?php if ($log['duration_seconds']): ?>
                                    • <?= $log['duration_seconds'] ?> сек.
                                <?php endif; ?>
                            </div>
                        </div>
                        
                        <div class="log-stats">
                            <span>Найдено: <?= $log['items_found'] ?></span>
                            <span>Добавлено: <?= $log['items_added'] ?></span>
                            <span>Обновлено: <?= $log['items_updated'] ?></span>
                        </div>
                        
                        <?php if ($log['errors']): ?>
                        <div style="margin-top: 10px; padding: 10px; background: rgba(248, 81, 73, 0.1); border-radius: 6px; color: var(--danger); font-size: 0.9rem;">
                            <strong>Ошибки:</strong> <?= htmlspecialchars($log['errors']) ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                <div style="text-align: center; padding: 30px; color: var(--text-secondary);">
                    <p>Запусков парсера еще не было</p>
                    <p style="font-size: 0.9rem; margin-top: 10px;">Нажмите "Тестовый запуск" для демонстрации</p>
                </div>
                <?php endif; ?>
            </div>
        </main>
    </div>
    
    <script>
    function toggleAllCategories(checkbox) {
        const checkboxes = document.querySelectorAll('input[name="categories[]"]');
        checkboxes.forEach(cb => {
            cb.checked = checkbox.checked;
        });
    }
    
    function clearItems() {
        if (confirm('ВНИМАНИЕ! Вы уверены, что хотите очистить всю базу предметов?\n\nЭто действие удалит все предметы и может повлиять на существующие сделки.')) {
            if (confirm('Это действие нельзя отменить! Все предметы будут удалены. Продолжить?')) {
                window.location.href = 'clear_items.php';
            }
        }
    }
    
    // Автообновление статуса парсера
    function updateParserStatus() {
        const runningItems = document.querySelectorAll('.log-item.running');
        if (runningItems.length > 0) {
            // Обновляем страницу если есть выполняющиеся задачи
            setTimeout(() => {
                window.location.reload();
            }, 5000);
        }
    }
    
    // Проверяем статус каждые 5 секунд
    setInterval(updateParserStatus, 5000);
    
    // Инициализация
    document.addEventListener('DOMContentLoaded', function() {
        console.log('Парсер загружен');
    });
    </script>
</body>
</html>