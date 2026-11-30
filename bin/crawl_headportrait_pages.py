import requests

base_url = "http://192.168.1.21/app1/headportrait/list/?page={}"

for page in range(4558, 4559):
    url = base_url.format(page)
    try:
        resp = requests.get(url, timeout=10)
        print(url)
        print(page, resp.status_code, len(resp.text))
        with open("headportrait_pages.txt", "a", encoding="utf-8") as f:
            f.write(resp.text + "\n")
    except Exception as e:
        print(page, "ERROR", e)