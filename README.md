# 2th Chat

ห้องแชท (chatbox) สำหรับเว็บบอร์ด Discuz! X5 มีทั้งภาษาไทย อังกฤษ จีนตัวย่อ และจีนตัวเต็ม (ใช้ภาษาตามเว็บบอร์ด)

A chatbox plugin for Discuz! X5, in Thai, English, Simplified Chinese and Traditional Chinese (it follows the forum's language).

- ต้นฉบับจากคุณ [newz](https://github.com/newz/2thchat)
- ปัจจุบันพัฒนาโดย [popiazaza](https://github.com/popiazaza/2thchat)
- กระทู้พัฒนาที่ [ดิสคัสอินไทย](https://www.discuz.in.th/thread/5/1/1/)
- สิ่งที่เปลี่ยนในแต่ละเวอร์ชัน: [CHANGELOG.md](CHANGELOG.md)

## ความสามารถ

- ห้องแชทรวมบนหน้าแรกของบอร์ด และหน้าห้องแชทเต็มจอ
- แชทส่วนตัว พร้อมจำนวนข้อความที่ยังไม่ได้อ่าน
- ตอบกลับข้อความ (เลือกตอบเฉพาะบางส่วนได้ ปัดข้อความไปทางขวาบนมือถือเพื่อตอบกลับ), @ชื่อสมาชิก (มีรายชื่อให้เลือกขณะพิมพ์), เสียงแจ้งเตือนเมื่อถูกกล่าวถึง และไฮไลต์ข้อความที่กล่าวถึงเรา
- คำสั่ง `/` เช่น `/msg`, `/ban`, `/unban`, `/notice`, `/clear`, `/help` (มีรายการคำสั่งให้เลือก)
- อีโมจิ, อัปโหลดรูป, BBCode และแก้ไข/ลบข้อความ
- ค้นหาและส่ง GIF (ปุ่ม GIF หรือคำสั่ง `/gif คำค้น`) ผ่าน KLIPY ใช้ได้ฟรี แค่สร้าง API key ที่ [partner.klipy.com](https://partner.klipy.com) แล้วใส่ในการตั้งค่าปลั๊กอิน
- รายชื่อสมาชิกที่ออนไลน์อยู่ในห้องแชท
- ธีมสว่าง/มืด และการตั้งค่าของสมาชิกแต่ละคน (เสียง, ธีม, ขนาดตัวอักษร, ความสูงห้องแชท)
- หน้าจอมือถือ (ธีมมือถือของ Discuz): ห้องแชทเต็มจอ และการ์ดข้อความล่าสุดบนหน้าแรก
- ต่อเติมได้ด้วยส่วนเสริม (ดูด้านล่าง)

## ความต้องการของระบบ

- Discuz! X5.0 ขึ้นไป

## วิธีการติดตั้ง

1. ดาวน์โหลดไฟล์จาก [Releases](https://github.com/popiazaza/2thchat/releases/) แล้วแตกไฟล์ออกมา
2. อัปโหลดโฟลเดอร์ `th_chat` ไปไว้ที่ `source/plugin/` ของเว็บบอร์ด
3. เข้าไปที่ **ศูนย์ผู้ดูแล (AdminCP)** > **ปลั๊กอิน**
4. คลิก **ติดตั้ง** ที่ปลั๊กอิน **2th Chat** แล้วคลิก **เปิดใช้งาน**

ถ้าต้องการส่วนเสริม ให้อัปโหลดโฟลเดอร์ของส่วนเสริมไปที่ `source/plugin/` แล้วติดตั้งแบบเดียวกัน **หลังจาก** ติดตั้ง 2th Chat แล้ว

## วิธีการอัปเกรด

1. **สำรองฐานข้อมูลก่อน** (เวอร์ชัน 5.0.0 ย้ายข้อมูลแชทไปตารางใหม่)
2. อัปโหลดโฟลเดอร์ `th_chat` เวอร์ชันใหม่ทับของเดิมใน `source/plugin/`
3. เข้าไปที่ **ศูนย์ผู้ดูแล (AdminCP)** > **ปลั๊กอิน** แล้วคลิก **อัปเกรด** ที่ปลั๊กอิน **2th Chat**

การอัปเกรดจาก 3.x เป็น 5.0.0 จะเก็บข้อความ การตั้งค่า และการแบนไว้ทั้งหมด และลบไฟล์เก่าที่ไม่ใช้แล้วให้เอง

> **แจ้งเตือนกระทู้ใหม่ย้ายไปเป็นส่วนเสริมแล้ว** ถ้าเคยเปิด "โพสต์กระทู้ใหม่ไปยังห้องแชท" ไว้ ให้ติดตั้งส่วนเสริม **2th Chat Thread Notices** (`th_chat_threadnotice`) หลังอัปเกรด การตั้งค่าเดิมจะถูกนำไปใช้ให้อัตโนมัติ ถ้าไม่ติดตั้ง ห้องแชทจะไม่แจ้งกระทู้ใหม่อีก

## ส่วนเสริม (add-ons)

ส่วนเสริมเป็นปลั๊กอินแยก ติดตั้งเฉพาะที่ต้องการ (ต้องใช้ 2th Chat 5.0.0 ขึ้นไป)

| ส่วนเสริม | โฟลเดอร์ | ทำอะไร |
|---|---|---|
| 2th Chat Thread Notices | `th_chat_threadnotice` | แจ้งในห้องแชทเมื่อมีกระทู้ใหม่หรือกระทู้ถูกแก้ไข (ผู้โพสต์เลือกได้) |
| 2th Chat New Member | `th_chat_newmember` | แจ้งในห้องแชทเมื่อมีสมาชิกใหม่ |
| 2th Chat Discord | `th_chat_discord` | เชื่อมห้องแชทกับช่องใน Discord ทั้งส่งและรับข้อความ |

Writing your own add-on: see [ADDONS.md](ADDONS.md).

### ตั้งค่า 2th Chat Discord

1. **ส่งข้อความไป Discord:** ในช่องของ Discord ไปที่ **ตั้งค่าช่อง** > **การเชื่อมต่อ** > **Webhooks** สร้าง Webhook แล้วนำ URL มาใส่ในการตั้งค่า
2. **รับข้อความจาก Discord:** สร้างบอทที่ [Discord Developer Portal](https://discord.com/developers/applications) ในหน้า **Bot** เปิด **Message Content Intent** เชิญบอทเข้าเซิร์ฟเวอร์ ให้สิทธิ์ **View Channel** และ **Read Message History** ในช่องนั้น แล้วใส่โทเค็นของบอทกับ ID ของช่อง
3. **สมาชิกที่ออนไลน์ใน Discord** (ไม่บังคับ): เปิด **Presence Intent** และ **Server Members Intent** ของบอทด้วย
4. **เชื่อมบัญชี, DM และการเตือนให้เชื่อมบัญชี** ต้องติดตั้งปลั๊กอิน **DIT Discord Authentication** (`dit_discordauth`) และบอทต้องอยู่เซิร์ฟเวอร์เดียวกับสมาชิก

รายละเอียดของแต่ละค่าอยู่ในหน้าตั้งค่าของปลั๊กอิน

## สำหรับนักพัฒนา

- `tools/build.sh` สร้างไฟล์ `th_chat.min.js` และ `th_chat.min.css` ใหม่ (ต้องมี Node.js)
- `tests/` ชุดทดสอบที่รันในเว็บบอร์ดทดสอบ: `php tests/<ชื่อ>.php /path/to/discuz`
- `tools/browser-test.sh` ทดสอบหน้าแชทในเบราว์เซอร์ (`tests/browser.js`) ด้วยสมาชิกสองคน ต้องมี Node.js และ Google Chrome วิธีตั้งค่าอยู่ต้นไฟล์ `tests/browser.js`

## เครดิตและสัญญาอนุญาต

- ต้นฉบับโดย [newz](https://github.com/newz/2thchat)
- พัฒนาต่อโดย [popiazaza](https://github.com/popiazaza/2thchat) ตั้งแต่เวอร์ชัน 2.x เป็นต้นมา โดยเวอร์ชัน 5.0.0 เขียนใหม่เกือบทั้งหมด
- สัญญาอนุญาต [Apache License 2.0](LICENSE) ทั้งต้นฉบับและเวอร์ชันปัจจุบัน ส่วนเสริมทั้งสามตัว (`th_chat_discord`, `th_chat_newmember`, `th_chat_threadnotice`) ใช้สัญญาอนุญาต MIT ดูไฟล์ `LICENSE` ในโฟลเดอร์ของแต่ละตัว

เครดิตทั้งสองแสดงอยู่ท้ายหน้าต่างตั้งค่าของห้องแชทด้วย

Originally by [newz](https://github.com/newz/2thchat); maintained by
[popiazaza](https://github.com/popiazaza/2thchat) since 2.x, with 5.0.0 being close to a rewrite.
Both the original and this version are under the [Apache License 2.0](LICENSE). The three add-ons
(`th_chat_discord`, `th_chat_newmember`, `th_chat_threadnotice`) are MIT, see the `LICENSE` in each
add-on's folder. The same credits
are shown at the bottom of the chat's settings panel.
