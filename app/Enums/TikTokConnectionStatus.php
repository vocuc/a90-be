<?php

namespace App\Enums;

/** Trạng thái kết nối TikTok của kênh (tiktok_connections.status). Huỷ kết nối trên A51 = xoá dòng. */
enum TikTokConnectionStatus: string
{
    case Active = 'active';
    // Làm mới token thất bại / người dùng gỡ quyền A51 trong app TikTok: phải kết nối lại
    case Expired = 'expired';
}
