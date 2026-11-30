import argparse
import csv
import os
from datetime import datetime, timedelta, timezone
from pathlib import Path
from urllib.parse import quote

import cv2
from ultralytics import YOLO


def main():
    parser = argparse.ArgumentParser(description="在海康录像回放中查找有人画面")
    parser.add_argument("--start", help="开始时间，如 20261130T100000Z；默认当天 08:00 UTC")
    parser.add_argument("--end", help="结束时间，如 20261130T110000Z；默认当天 18:00 UTC")
    parser.add_argument("--channel", type=int, default=1, help="通道号，默认 1")
    parser.add_argument("--stream", type=int, choices=[1, 2], default=1,
                        help="码流：1 主码流，2 子码流")
    parser.add_argument("--sample-seconds", type=float, default=2,
                        help="截图和检测间隔秒数，默认每 2 秒处理一帧")
    parser.add_argument("--confidence", type=float, default=0.4,
                        help="置信度阈值，默认 0.4")
    parser.add_argument("--output", default="people_hits", help="输出目录")
    parser.add_argument("--model", default="yolov8n.pt", help="YOLO 权重文件")
    args = parser.parse_args()

    if args.start is None and args.end is None:
        today = datetime.now(timezone.utc).date()
        start_dt = datetime.combine(today, datetime.min.time(), timezone.utc).replace(
            hour=8
        )
        end_dt = start_dt.replace(hour=18)
        args.start = start_dt.strftime("%Y%m%dT%H%M%SZ")
        args.end = end_dt.strftime("%Y%m%dT%H%M%SZ")
    elif args.start is None or args.end is None:
        parser.error("--start 和 --end 必须同时提供")

    host = '192.168.1.200'
    user = 'admin'
    password = 'admin123'

    start_dt = datetime.strptime(args.start, "%Y%m%dT%H%M%SZ").replace(
        tzinfo=timezone.utc
    )
    end_dt = datetime.strptime(args.end, "%Y%m%dT%H%M%SZ").replace(
        tzinfo=timezone.utc
    )
    if end_dt <= start_dt:
        raise ValueError("结束时间必须晚于开始时间")
    if args.sample_seconds <= 0:
        raise ValueError("--sample-seconds 必须大于 0")

    # 例如通道 1 主码流为 101，子码流为 102。
    track = f"{args.channel}0{args.stream}"
    rtsp_url = (
        f"rtsp://{quote(user, safe='')}:{quote(password, safe='')}"
        f"@{host}:554/Streaming/tracks/{track}"
        f"?starttime={args.start}&endtime={args.end}"
    )

    output_dir = Path(args.output)
    output_dir.mkdir(parents=True, exist_ok=True)
    snapshots_dir = output_dir / "snapshots"
    csv_path = output_dir / "detections.csv"

    model = YOLO(args.model)
    cap = cv2.VideoCapture(rtsp_url, cv2.CAP_FFMPEG)
    if not cap.isOpened():
        raise RuntimeError(
            "无法打开录像流。请检查设备地址、账号权限、通道号、录像是否存在，"
            "以及设备是否支持该 RTSP 回放地址。"
        )

    fps = cap.get(cv2.CAP_PROP_FPS)
    if not fps or fps <= 0:
        fps = 25.0

    frame_index = 0
    next_sample = 0.0
    sampled_frames = 0
    saved_frames = set()

    with csv_path.open("w", newline="", encoding="utf-8-sig") as file:
        writer = csv.writer(file)
        writer.writerow(["时间(UTC，估算)", "图片", "置信度", "x1", "y1", "x2", "y2"])

        try:
            while True:
                ok, frame = cap.read()
                if not ok:
                    break

                elapsed = frame_index / fps
                frame_index += 1

                if elapsed < next_sample:
                    continue
                next_sample += args.sample_seconds

                current_time = start_dt + timedelta(seconds=elapsed)
                if current_time > end_dt:
                    break

                day_dir = current_time.strftime("%Y-%m-%d")
                frame_name = f"frame_{current_time.strftime('%Y%m%dT%H%M%S')}_{frame_index}.jpg"
                day_snapshots_dir = snapshots_dir / day_dir
                day_snapshots_dir.mkdir(parents=True, exist_ok=True)
                snapshot_path = day_snapshots_dir / frame_name
                if not cv2.imwrite(str(snapshot_path), frame):
                    raise RuntimeError(f"保存截图失败：{snapshot_path}")
                sampled_frames += 1

                result = model.predict(
                    frame, classes=[0], conf=args.confidence, verbose=False
                )[0]

                if result.boxes is None or len(result.boxes) == 0:
                    continue

                image_filename = (
                    f"person_{current_time.strftime('%Y%m%dT%H%M%S')}_{frame_index}.jpg"
                )
                image_name = (Path(day_dir) / image_filename).as_posix()
                day_output_dir = output_dir / day_dir
                day_output_dir.mkdir(parents=True, exist_ok=True)
                image_path = day_output_dir / image_filename
                annotated = frame.copy()

                for box in result.boxes:
                    x1, y1, x2, y2 = map(int, box.xyxy[0].tolist())
                    confidence = float(box.conf[0])
                    cv2.rectangle(annotated, (x1, y1), (x2, y2), (0, 255, 0), 2)
                    cv2.putText(
                        annotated, f"person {confidence:.2f}", (x1, max(y1 - 8, 20)),
                        cv2.FONT_HERSHEY_SIMPLEX, 0.6, (0, 255, 0), 2
                    )
                    writer.writerow([
                        current_time.isoformat(), image_name, f"{confidence:.3f}",
                        x1, y1, x2, y2
                    ])

                if image_name not in saved_frames:
                    if not cv2.imwrite(str(image_path), annotated):
                        raise RuntimeError(f"保存图片失败：{image_path}")
                    saved_frames.add(image_name)

        finally:
            cap.release()

    print(
        f"完成：截图 {sampled_frames} 帧，找到 {len(saved_frames)} 帧有人，"
        f"截图目录：{snapshots_dir.resolve()}"
    )
    print(f"检测记录：{csv_path.resolve()}")


if __name__ == "__main__":
    main()