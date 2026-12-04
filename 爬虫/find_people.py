import argparse
import csv
import os
from datetime import datetime, timedelta, timezone
from pathlib import Path
from urllib.parse import quote

import cv2
from ultralytics import YOLO


def parse_date(value):
    value = value.strip()
    for date_format in ("%Y%m%d", "%Y-%m-%d"):
        try:
            return datetime.strptime(value, date_format).date()
        except ValueError:
            pass
    raise ValueError(f"日期格式无效：{value}，请使用 20261130 或 2026-11-30")


def parse_hour(value):
    value = value.strip()
    try:
        if ":" not in value:
            hour = int(value)
            minute = 0
        else:
            parts = value.split(":")
            if len(parts) not in (2, 3):
                raise ValueError
            hour = int(parts[0])
            minute = int(parts[1])
            if len(parts) == 3:
                if int(parts[2]) != 0:
                    raise ValueError
        if not 0 <= hour <= 23 or not 0 <= minute <= 59:
            raise ValueError
        return hour, minute
    except (TypeError, ValueError):
        raise ValueError(f"时间格式无效：{value}，请使用 08:00")


def expand_days(day_values):
    dates = []
    for raw_value in day_values:
        for value in raw_value.split(","):
            value = value.strip()
            if not value:
                continue
            if len(value) >= 21 and value[10:11] == "-" and value[:10].count("-") == 2:
                first = parse_date(value[:10])
                last = parse_date(value[11:])
                if last < first:
                    raise ValueError("日期范围的结束日期不能早于开始日期")
                current = first
                while current <= last:
                    dates.append(current)
                    current += timedelta(days=1)
                continue
            if "-" in value and not value.startswith("-"):
                parts = value.split("-")
                if len(parts) == 2 and all(len(p) in (8, 10) for p in parts):
                    first = parse_date(parts[0])
                    last = parse_date(parts[1])
                    if last < first:
                        raise ValueError("日期范围的结束日期不能早于开始日期")
                    current = first
                    while current <= last:
                        dates.append(current)
                        current += timedelta(days=1)
                    continue
            dates.append(parse_date(value))

    unique_dates = list(dict.fromkeys(dates))
    if not unique_dates:
        raise ValueError("至少需要指定一个日期")
    return unique_dates


def main():
    parser = argparse.ArgumentParser(description="在海康录像回放中查找有人画面")
    parser.add_argument("--start", help="精确开始时间，如 20261130T100000Z")
    parser.add_argument("--end", help="精确结束时间，如 20261130T110000Z")
    parser.add_argument(
        "--days", "--dates", nargs="+",
        help="指定日期，可用空格或逗号分隔；支持起止日期，如 20261130 20261201 或 20261130-20261203",
    )
    parser.add_argument("--start-date", help="日期范围开始日期，如 20261130")
    parser.add_argument("--end-date", help="日期范围结束日期，如 20261203")
    parser.add_argument("--start-hour", "--hour-start", help="每日开始时间，如 08:00")
    parser.add_argument("--end-hour", "--hour-end", help="每日结束时间，如 18:00")
    parser.add_argument(
        "--hour-range",
        help="每日时间范围，如 08:00-18:00；不能跨越午夜",
    )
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

    if (args.start is None) != (args.end is None):
        parser.error("--start 和 --end 必须同时提供")
    if args.start is not None and args.days is not None:
        parser.error("精确区间 --start/--end 不能与 --days 同时使用")
    if args.start is not None and (
        args.start_date is not None or args.end_date is not None
    ):
        parser.error("精确区间 --start/--end 不能与 --start-date/--end-date 同时使用")
    if args.start is not None and (
        args.hour_range is not None
        or args.start_hour is not None
        or args.end_hour is not None
    ):
        parser.error("精确区间 --start/--end 不能与每日时间范围参数同时使用")
    if (args.start_date is None) != (args.end_date is None):
        parser.error("--start-date 和 --end-date 必须同时提供")
    if args.days is not None and (
        args.start_date is not None or args.end_date is not None
    ):
        parser.error("--days 不能与 --start-date/--end-date 同时使用")
    if args.start_hour is not None and args.end_hour is None:
        parser.error("--start-hour 和 --end-hour 必须同时提供")
    if args.end_hour is not None and args.start_hour is None:
        parser.error("--start-hour 和 --end-hour 必须同时提供")
    if args.hour_range is not None and (
        args.start_hour is not None or args.end_hour is not None
    ):
        parser.error("--hour-range 不能与 --start-hour/--end-hour 同时使用")

    host = '192.168.1.200'
    user = 'admin'
    password = 'admin123'

    if args.sample_seconds <= 0:
        raise ValueError("--sample-seconds 必须大于 0")

    segments = []
    if args.start is not None:
        start_dt = datetime.strptime(args.start, "%Y%m%dT%H%M%SZ").replace(
            tzinfo=timezone.utc
        )
        end_dt = datetime.strptime(args.end, "%Y%m%dT%H%M%SZ").replace(
            tzinfo=timezone.utc
        )
        if end_dt <= start_dt:
            raise ValueError("结束时间必须晚于开始时间")
        segments.append((start_dt, end_dt))
    else:
        if args.days is not None:
            dates = expand_days(args.days)
        elif args.start_date is not None:
            first = parse_date(args.start_date)
            last = parse_date(args.end_date)
            if last < first:
                raise ValueError("日期范围的结束日期不能早于开始日期")
            dates = []
            current = first
            while current <= last:
                dates.append(current)
                current += timedelta(days=1)
        else:
            dates = [datetime.now(timezone.utc).date()]

        if args.hour_range is not None:
            if "-" not in args.hour_range:
                raise ValueError("--hour-range 格式应为 08:00-18:00")
            start_hour_text, end_hour_text = args.hour_range.split("-", 1)
            start_hour = parse_hour(start_hour_text)
            end_hour = parse_hour(end_hour_text)
        else:
            start_hour = parse_hour(args.start_hour) if args.start_hour else (8, 0)
            end_hour = parse_hour(args.end_hour) if args.end_hour else (18, 0)

        for date in dates:
            start_dt = datetime.combine(date, datetime.min.time(), timezone.utc).replace(
                hour=start_hour[0], minute=start_hour[1]
            )
            end_dt = datetime.combine(date, datetime.min.time(), timezone.utc).replace(
                hour=end_hour[0], minute=end_hour[1]
            )
            if end_dt <= start_dt:
                raise ValueError(f"{date} 的结束时间必须晚于开始时间，不能跨越午夜")
            segments.append((start_dt, end_dt))

    output_dir = Path(args.output)
    output_dir.mkdir(parents=True, exist_ok=True)
    snapshots_dir = output_dir / "snapshots"
    csv_path = output_dir / "detections.csv"

    model = YOLO(args.model)
    frame_index = 0
    sampled_frames = 0
    saved_frames = set()

    with csv_path.open("w", newline="", encoding="utf-8-sig") as file:
        writer = csv.writer(file)
        writer.writerow(["时间(UTC，估算)", "图片", "置信度", "x1", "y1", "x2", "y2"])

        track = f"{args.channel}0{args.stream}"
        for segment_start_dt, segment_end_dt in segments:
            start_text = segment_start_dt.strftime("%Y%m%dT%H%M%SZ")
            end_text = segment_end_dt.strftime("%Y%m%dT%H%M%SZ")
            rtsp_url = (
                f"rtsp://{quote(user, safe='')}:{quote(password, safe='')}"
                f"@{host}:554/Streaming/tracks/{track}"
                f"?starttime={start_text}&endtime={end_text}"
            )
            cap = cv2.VideoCapture(rtsp_url, cv2.CAP_FFMPEG)
            if not cap.isOpened():
                raise RuntimeError(
                    "无法打开录像流。请检查设备地址、账号权限、通道号、录像是否存在，"
                    f"以及该时段是否存在录像：{start_text} 到 {end_text}"
                )

            fps = cap.get(cv2.CAP_PROP_FPS)
            if not fps or fps <= 0:
                fps = 25.0

            next_sample = 0.0
            segment_frame_index = 0
            try:
                while True:
                    ok, frame = cap.read()
                    if not ok:
                        break

                    elapsed = segment_frame_index / fps
                    segment_frame_index += 1
                    frame_index += 1

                    if elapsed < next_sample:
                        continue
                    next_sample += args.sample_seconds

                    current_time = segment_start_dt + timedelta(seconds=elapsed)
                    if current_time > segment_end_dt:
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