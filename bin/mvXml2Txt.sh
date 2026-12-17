#!/bin/bash
# 将当前目录下的所有 .xml 文件重命名为 .txt 文件
for f in *.xml; do
    #${}的用法
  echo "mv $f → ${f%.xml}.txt"
  mv "$f" "${f%.xml}.txt"
 done
