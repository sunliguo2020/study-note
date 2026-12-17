#!/bin/bash
#==============================================================
# 脚本名称: update_user_phone.sh
# 功能描述: 将 user_phone 表中指定 busi_nbr 的记录的 is_delete 置为 0
# 使用方法: ./update_user_phone.sh <busi_nbr文件路径>
# 示例:     ./update_user_phone.sh busi_nbr.txt
#==============================================================

set -e  # 遇到错误立即退出

# ---------- 数据库连接配置 ----------
DB_HOST="127.0.0.1"
DB_PORT="3306"
DB_USER="root"
DB_PASS="xxxx"
DB_NAME="xxxx"

# ---------- 参数校验 ----------
if [ $# -ne 1 ]; then
    echo "用法: $0 <busi_nbr文件路径>"
    echo "示例: $0 busi_nbr.txt"
    exit 1
fi

BUSI_NBR_FILE="$1"

if [ ! -f "$BUSI_NBR_FILE" ]; then
    echo "错误: 文件不存在 -> $BUSI_NBR_FILE"
    exit 1
fi

# ---------- 生成批量更新SQL ----------
# 使用 IN 条件进行批量更新，效率高
# 先将文件内容转为 'nbr1','nbr2',... 格式
echo "开始处理文件: $BUSI_NBR_FILE"

# 过滤空行、去空格、去重，拼成 IN 列表
IN_LIST=$(grep -v '^\s*$' "$BUSI_NBR_FILE" \
    | sed 's/[[:space:]]//g' \
    | sort -u \
    | awk '{printf "%s'\''%s'\''", (NR==1?"":","), $0}')

if [ -z "$IN_LIST" ]; then
    echo "错误: 文件中没有有效的 busi_nbr"
    exit 1
fi

COUNT=$(echo "$IN_LIST" | tr ',' '\n' | wc -l | tr -d ' ')
echo "共读取到 $COUNT 个有效的 busi_nbr"

# ---------- 构造SQL ----------
SQL="UPDATE app1_shoujihao SET is_delete = 0 WHERE busi_nbr IN (${IN_LIST});"

echo "执行的SQL语句："
echo "$SQL"
echo "----------------------------------------"

# ---------- 执行更新 ----------
mysql -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USER" -p"$DB_PASS" "$DB_NAME" -e "$SQL"

if [ $? -eq 0 ]; then
    echo "✅ 更新成功！"
else
    echo "❌ 更新失败！"
    exit 1
fi