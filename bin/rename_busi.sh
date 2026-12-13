#!/bin/bash
for file in ./#*; do
    if [ -f "$file" ]; then
        busi_nbr=$(grep -oP '<BUSI_NBR>\K[^<]+' "$file")
        if [ -z "$busi_nbr" ]; then
            echo "⚠️ $file 未找到 BUSI_NBR，跳过"
            continue
        fi
        new_name="${busi_nbr}.txt"
        if [ -f "$new_name" ]; then
            echo "❌ $file → $new_name 已存在，跳过，防止覆盖"
            continue
        fi
        mv -v "$file" "$new_name"
    fi
done
