import requests
from bs4 import BeautifulSoup
import sqlite3
import time
from urllib.parse import urljoin

def get_page_soup(url):
    """Загружает страницу и возвращает BeautifulSoup объект."""
    print(f"Загружаем страницу: {url}")
    headers = {'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'}
    response = requests.get(url, headers=headers)
    if response.status_code != 200:
        print(f"  Ошибка загрузки страницы: {response.status_code}")
        return None
    return BeautifulSoup(response.text, 'html.parser')

def parse_structured_page(soup, main_category, base_url):
    """Парсит страницу с подкатегориями (оружие, броня, обвесы)."""
    items_found = 0
    
    # Ищем все контейнеры с карточками предметов
    # Вместо поиска по кнопкам подкатегорий, ищем непосредственно карточки
    item_cards = soup.find_all('a', class_='relative flex h-40 animate-fade-out overflow-hidden rounded border border-primary bg-secondary')
    
    if item_cards:
        print(f"  Найдено карточек: {len(item_cards)}")
        
        for card in item_cards:
            # Извлекаем название
            name_tag = card.find('p', class_='absolute inset-x-0 bottom-0 overflow-hidden text-ellipsis whitespace-nowrap bg-[#2f2f2f] p-2 text-sm')
            if not name_tag:
                name_tag = card.find('p', class_=lambda x: x and 'text' in str(x))
            
            item_name = name_tag.text.strip() if name_tag else "Неизвестный предмет"
            
            # Извлекаем URL
            item_url = card.get('href')
            if item_url:
                if not item_url.startswith(('http://', 'https://')):
                    item_url = urljoin(base_url, item_url)
            else:
                print(f"    ВНИМАНИЕ: Не найден URL для карточки: {item_name}")
                continue
            
            # Извлекаем изображение
            img_url = None
            img_tag = card.find('img')
            if img_tag and img_tag.get('src'):
                img_src = img_tag['src']
                img_url = urljoin(base_url, img_src)
            
            # Определяем подкатегорию (постараемся найти ближайшую кнопку)
            subcategory_name = main_category  # по умолчанию
            
            # Сохраняем в БД
            save_to_db(item_name, main_category, subcategory_name, item_url, img_url)
            items_found += 1
            print(f"    Обработан: {item_name} (URL: {item_url})")
            
            time.sleep(0.05)
    
    return items_found

def parse_simple_list_page(soup, main_category, base_url):
    """Парсит страницы-списки (артефакты, устройства и т.д.)."""
    items_found = 0
    
    # Для страниц-списков на Stalcraft Wiki ищем карточки с предметами
    # Похожая структура, но без подкатегорий
    
    # Ищем все карточки предметов (они могут быть в разных контейнерах)
    item_cards = soup.find_all('a', class_=lambda x: x and 'flex' in x and 'rounded' in x and 'border' in x)
    
    if not item_cards:
        # Альтернативный поиск: ищем любые ссылки с изображениями и названиями
        item_cards = soup.find_all('a', href=lambda x: x and x.startswith('/wiki/') and not x.endswith(('.png', '.jpg', '.jpeg', '.gif')))
    
    for card in item_cards:
        # Получаем URL предмета
        item_url = card.get('href')
        if not item_url:
            continue
            
        # Создаем полный URL
        if not item_url.startswith(('http://', 'https://')):
            item_url = urljoin(base_url, item_url)
        
        # Извлекаем название предмета
        item_name = ""
        
        # Попробуем найти название в разных местах
        # 1. В теге <p> с определенными классами
        name_tag = card.find('p', class_=lambda x: x and any(cls in str(x) for cls in ['text', 'overflow', 'ellipsis', 'whitespace']))
        if name_tag:
            item_name = name_tag.text.strip()
        
        # 2. В атрибуте alt изображения
        if not item_name:
            img_tag = card.find('img')
            if img_tag and img_tag.get('alt'):
                item_name = img_tag['alt'].strip()
        
        # 3. В любом текстовом элементе внутри карточки
        if not item_name:
            # Ищем текст в дочерних элементах
            text_elements = card.find_all(string=True, recursive=True)
            for text in text_elements:
                text = text.strip()
                if len(text) > 2 and text not in ['Все', 'Назад', 'Далее']:
                    item_name = text
                    break
        
        if not item_name or len(item_name) < 2:
            continue
        
        # Извлекаем URL изображения
        img_url = None
        img_tag = card.find('img')
        if img_tag and img_tag.get('src'):
            img_src = img_tag['src']
            img_url = urljoin(base_url, img_src)
        
        # Сохраняем в БД
        save_to_db(item_name, main_category, main_category, item_url, img_url)
        items_found += 1
        
        print(f"    Найден: {item_name} (URL: {item_url})")
    
    # Если не нашли карточки, попробуем старый метод как запасной вариант
    if items_found == 0:
        print(f"  Не найдены карточки предметов, пробуем альтернативный метод...")
        
        # Ищем все ссылки на страницы предметов
        wiki_links = soup.find_all('a', href=lambda x: x and '/wiki/' in x and not x.startswith('#'))
        
        for link in wiki_links:
            link_text = link.text.strip()
            href = link.get('href', '')
            
            if len(link_text) < 2 or link_text in ['Все', 'Назад', 'Далее', 'Предыдущая', 'Следующая', '']:
                continue
            
            # Проверяем, что это ссылка на конкретный предмет (а не на категорию)
            if not any(cat in href.lower() for cat in ['/weapon', '/armor', '/artefacts', '/attachments', '/devices', '/containers', '/backpacks', '/other']):
                item_url = urljoin(base_url, href)
                
                # Ищем изображение
                img_url = None
                img_tag = link.find('img')
                if img_tag and img_tag.get('src'):
                    img_url = urljoin(base_url, img_tag['src'])
                
                save_to_db(link_text, main_category, main_category, item_url, img_url)
                items_found += 1
                print(f"    Найден (альт.метод): {link_text} (URL: {item_url})")
    
    return items_found

def save_to_db(name, main_cat, subcat, wiki_url, image_url):
    """Сохраняет или обновляет предмет в базе данных."""
    conn = sqlite3.connect('stalcraft_tracker.db')
    cursor = conn.cursor()
    
    # Проверяем существование
    cursor.execute('SELECT id FROM items WHERE name = ?', (name,))
    existing = cursor.fetchone()
    
    if existing:
        # ОБНОВЛЯЕМ существующий предмет - ДОБАВЛЯЕМ wiki_url
        cursor.execute('''
            UPDATE items SET category = ?, subcategory = ?, wiki_url = ?, 
            image_url = ?, last_updated = CURRENT_TIMESTAMP WHERE id = ?
        ''', (main_cat, subcat, wiki_url, image_url, existing[0]))
        print(f"    Обновлён: {name} (URL: {wiki_url})")
    else:
        # Добавляем новый предмет С URL
        cursor.execute('''
            INSERT INTO items (name, category, subcategory, added_date, 
            is_from_wiki, wiki_url, image_url)
            VALUES (?, ?, ?, CURRENT_TIMESTAMP, 1, ?, ?)
        ''', (name, main_cat, subcat, wiki_url, image_url))
        print(f"    Добавлен: {name} (URL: {wiki_url})")
    
    conn.commit()
    conn.close()

def main():
    # Список всех URL для парсинга
    urls_to_parse = [
        ('https://stalcraft.wiki/items/weapon', 'Оружие'),
        ('https://stalcraft.wiki/items/armor', 'Броня'),
        ('https://stalcraft.wiki/items/artefacts', 'Артефакты'),
        ('https://stalcraft.wiki/items/attachments', 'Обвесы'),
        ('https://stalcraft.wiki/items/devices', 'Устройства'),
        ('https://stalcraft.wiki/items/containers', 'Контейнеры'),
        ('https://stalcraft.wiki/items/backpacks', 'Рюкзаки'),
        ('https://stalcraft.wiki/items/other', 'Прочее'),
    ]
    
    total_items = 0
    
    for url, main_category in urls_to_parse:
        print(f"\n=== Обрабатываем категорию: {main_category} ===")
        print(f"URL: {url}")
        soup = get_page_soup(url)
        if not soup:
            continue
        
        # Для отладки: сохраним HTML страницы
        with open(f'debug_{main_category}.html', 'w', encoding='utf-8') as f:
            f.write(str(soup))
        
        # Сначала попробуем найти карточки
        item_cards = soup.find_all('a', class_='relative flex h-40 animate-fade-out overflow-hidden rounded border border-primary bg-secondary')
        print(f"  Найдено карточек на странице: {len(item_cards)}")
        
        # Определяем тип страницы
        if len(item_cards) > 0:
            count = parse_structured_page(soup, main_category, url)
        else:
            count = parse_simple_list_page(soup, main_category, url)
        
        print(f"  Найдено предметов в категории: {count}")
        total_items += count
        time.sleep(1)  # Пауза между запросами к разным страницам
    
    print(f"\n{'='*50}")
    print(f"Готово! Всего обработано предметов: {total_items}")

if __name__ == "__main__":
    main()