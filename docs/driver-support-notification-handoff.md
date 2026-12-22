# งานฝั่ง Driver Support: endpoint รับแจ้งเตือนจาก ERP

เอกสารนี้ส่งให้ทีม Driver Support (หรือ Claude ที่ทำงานใน repository ของ Driver Support) ใช้คู่กับ [driver-notification-contract.md](driver-notification-contract.md) ถ้าสองไฟล์ขัดกัน ให้ยึด contract

## ส่งให้ Claude ฝั่ง Driver Support

คัดลอกข้อความนี้พร้อมแนบ `driver-notification-contract.md`:

> สร้าง endpoint รับแจ้งเตือนจาก ERP ตาม contract ที่แนบ (`driver-notification-contract.md`) ใน repository นี้ โดยใช้ภาษา framework ฐานข้อมูล และวิธีตรวจสิทธิ์ที่โปรเจกต์ใช้อยู่ ห้ามเพิ่ม dependency ใหม่โดยไม่ถามก่อน
>
> 1. อ่านโค้ดที่มีก่อน: ตารางผู้ใช้/คนขับ และวิธีที่ระบบจับคู่บัญชีแอปกับ `EMPLOYEE_CODE` แจ้งสิ่งที่พบก่อนเขียน
> 2. `POST` ตาม path ข้อ 2 ของ contract ตรวจ `Authorization: Bearer` แบบ constant-time ด้วย token ที่อ่านจาก environment (ห้าม hard-code ห้าม log)
> 3. ตรวจทุก field ตามข้อ 3 ตอบ error ตามข้อ 4 รับ field ที่ไม่รู้จักโดยไม่ error
> 4. กันซ้ำด้วย `id` ตามข้อ 5: `id` เดิมและเนื้อหาเดิม ตอบ `200` พร้อม `data` เดิม `id` เดิมแต่เนื้อหาต่าง ตอบ `409` ใช้ unique key ในฐานข้อมูล ไม่ใช่เช็คแล้วค่อย insert
> 5. เก็บข้อความ 1 แถว และผู้รับ 1 แถวต่อคนขับ (มีสถานะอ่านแล้ว) ระยะที่ 1 ผู้รับมาจาก `audience.type` = `EMPLOYEE` เท่านั้น
> 6. แอป: รายการข้อความของคนขับที่ล็อกอิน เรียงใหม่สุดก่อน ซ่อนที่เลย `expiresAt` จำนวนที่ยังไม่อ่าน และทำเครื่องหมายว่าอ่านแล้ว แสดง `body` 1 บรรทัดเป็นย่อหน้า หลายบรรทัดเป็น bullet escape ข้อความก่อนแสดง
> 7. เขียนเทสต์ครอบคลุม "ชุดทดสอบรับงาน" ข้างล่าง แล้วรายงานคำสั่งและผลจริง
> 8. ห้ามแตะข้อมูลจริงหรือ Production ใช้ข้อมูลสมมติ

## ชุดทดสอบรับงาน

ตั้ง `URL` และ `TOKEN` เป็นค่าของเครื่องทดสอบ แล้วรันทีละข้อ ไฟล์ `ok.json` คือตัวอย่าง "ตรวจแล้วไม่ผ่าน" ในข้อ 8 ของ contract โดยเปลี่ยน `audience.codes` เป็นรหัสคนขับทดสอบที่มีในระบบ

```sh
# 1. ครั้งแรก: 201, recipientCount 1
curl -s -w ' %{http_code}\n' -X POST "$URL" -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' --data @ok.json
# 2. ส่งซ้ำเหมือนเดิม: 200, data เดิม, แอปยังเห็นข้อความเดียว
curl -s -w ' %{http_code}\n' -X POST "$URL" -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' --data @ok.json
# 3. id เดิมแต่เปลี่ยน body: 409 ID_CONFLICT
# 4. ไม่มี token หรือ token ผิด: 401 UNAUTHORIZED
# 5. body เป็น string แทน array, body เป็น [] หรือมี 21 บรรทัด: 400 INVALID_FIELD, field "body"
# 6. category ที่ไม่รู้จัก เช่น "FINANCE": 201 แสดงด้วยป้ายกลาง
# 7. field ที่ไม่รู้จักเพิ่มเข้ามา (เช่น vehicleInspection): 201
# 8. audience.codes เป็นรหัสที่ไม่มี: 201, recipientCount 0, unmatchedCodes มีรหัสนั้น
# 9. body เกิน 64 KB: 413
# 10. JSON เสีย: 400 INVALID_JSON
# 11. expiresAt เป็นเวลาที่ผ่านไปแล้ว: รับได้ แต่ไม่แสดงในแอป
# 12. ข้อความที่มี <script> ใน body: แอปแสดงเป็นตัวอักษร ไม่รันสคริปต์
```

## เมื่อทำเสร็จ ส่งกลับมาให้ ERP

1. URL เต็มของ endpoint บนเครื่องทดสอบและ Production
2. token ของแต่ละเครื่อง ส่งทางช่องทางส่วนตัว ห้ามส่งในแชทกลุ่มหรืออีเมลที่ไม่เข้ารหัส
3. เพดาน rate limit
4. คำตอบเรื่องที่ต้องตกลงในข้อ 9 ของ contract

ฝั่ง ERP จะตั้ง `DRIVER_SUPPORT_NOTIFY_URL` และ `DRIVER_SUPPORT_NOTIFY_TOKEN` แล้วเปิด `DRIVER_SUPPORT_NOTIFY_ENABLED` บนเครื่องทดสอบก่อน
