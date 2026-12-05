# SAFE-OP — เส้นทาง API (API Routing)

URL หลักขึ้นต้นด้วย `/api/` และไม่มี `.php` โดยไฟล์ PHP เดิมยังเป็นจุดประมวลผลจริง `router.php` ใช้สำหรับ PHP built-in server ในเครื่องพัฒนาเท่านั้น ไม่ใช่การตั้งค่า Production

## ตารางเส้นทาง API

| URL หลัก | Method | ไฟล์ PHP | URL เดิม |
|---|---|---|---|
| `/api/account/profile` | GET | `account/profile.php` | `/account/profile.php` |
| `/api/user/signature` | GET, PUT, DELETE | `user/signature.php` | — |
| `/api/account/logout` | POST | `account/logout.php` | `/account/logout.php` |
| `/api/auth/challenge` | POST | `auth/challenge.php` | `/auth/challenge.php` |
| `/api/auth/microsoft-profile-exchange` | POST | `auth/microsoft-profile-exchange.php` | `/auth/microsoft-profile-exchange.php` |
| `/api/auth/microsoft-login` | POST | `auth/microsoft-login.php` | `/auth/microsoft-login.php` |
| `/api/driver/read` | GET | `driver/read.php` | `/driver/read.php` |
| `/api/driver/read.php` | GET | `driver/read.php` | — (compatibility) |
| `/api/driver/search` | GET | `driver/read.php` | `/driver/search.php` (compatibility) |
| `/api/driver/get` | GET | `driver/get.php` | `/driver/get.php` |
| `/api/driver/document` | GET | `driver/document.php` | — |
| `/api/driver/export` | GET | `driver/export.php` | `/driver/export.php` |
| `/api/driver/profile-image` | GET | `driver/profile-image.php` | `/driver/profile-image.php` |
| `/api/driver/health-check-document` | GET | `driver/health-check-document.php` | `/driver/health-check-document.php` |
| `/api/download/employee_profile` | GET | `driver/profile-image.php` | — |
| `/api/download/employee_healthcheckup` | GET | `driver/health-check-document.php` | — |
| `/api/download/employee_drivinglicense` | GET | `driver/driving-license-document.php` | — |
| `/api/download/employee_criminalrecord` | GET | `driver/criminal-record-document.php` | — |
| `/api/download/employee_idcard` | GET | `driver/id-card-document.php` | — |
| `/api/driver-support/driver` | GET | `driver-support/driver.php` | `/driver-support/driver.php` |
| `/api/driver-support/vehicle` | GET | `driver-support/vehicle.php` | `/driver-support/vehicle.php` |
| `/api/driver-support/vehicles` | GET | `driver-support/vehicles.php` | `/driver-support/vehicles.php` |

URL เดิมยังรองรับระหว่างการย้ายระบบ ทั้งสองรูปแบบเรียกไฟล์ PHP เดียวกันโดยไม่ redirect และคง method, query string, body, headers และ response bytes เดิม รวมถึง CORS และ OPTIONS ของแต่ละ endpoint โดย Driver Support จัดการ method เอง

`/download/incident_report.php` เป็นไฟล์ว่างเดิมนอกขอบเขตระบบ ยังไม่ยืนยันว่ามีผู้เรียกใช้งาน จึงคง URL เดิมไว้ใน development router โดยไม่เพิ่ม URL หลักหรือ API Contract ใหม่

Router คืน JSON 404 เมื่อ URL ไม่อยู่ใน allowlist และไม่สร้าง include path จากข้อมูลที่ผู้ใช้ส่งมา

## การรัน Local

รันจาก root ของ Backend:

```sh
php -S 127.0.0.1:8000 -t . router.php
```

เรียก `http://127.0.0.1:8000/api/...` ได้จากเครื่องเดียวกัน ส่วน Frontend ใช้ development proxy ผ่าน `http://localhost:3000/api/...` ตามการตั้งค่าที่ใช้งานจริง

## การตั้งค่า Production (IT)

ยืนยัน Production public path เป็น `https://kpattgroup.com/new-erp/api/` โดยคง internal route contract `/api/...` ไว้ ชนิด Web Server และวิธีตั้งค่า DirectAdmin ยังต้องให้ IT ตรวจสอบก่อนกำหนด mapping แบบเจาะจง รักษา method, query, body และ headers และส่งให้ PHP runtime ที่อนุมัติ ห้าม redirect POST ดู [Production entrypoint design](phase-3c-production-entrypoint.md) และ Git/release policy ใน [Deployment branch strategy](deployment-branch-strategy.md)

เปิดเฉพาะ API ที่ได้รับอนุมัติ ปิดการเข้าถึง `.env`, `.git`, `config/`, `objects/`, `middleware/`, `tests/`, `docs/`, `vendor/`, Composer metadata, utility scripts และ runtime/cache/logs ผ่าน HTTP ไม่เปิด repository ทั้งหมดเป็น public webroot

**สำคัญ:** Routing ไม่ใช่ Authorization; Search/Get/Export มี server-side standalone ERP authentication และ `driver.read` enforcement แต่ Production authentication ปิดโดย default (`STANDALONE_ERP_AUTH_ENABLED=false`) และ eligibility default เป็น `deny_all` ให้ IT อนุมัติ eligibility, origin, cookie/session topology และ deployment routing ก่อนเปิดใช้ ดู [การตั้งค่า Backend](backend-configuration.md) ส่วน Employee File ต้องยืนยัน upstream file security แยกต่างหาก
