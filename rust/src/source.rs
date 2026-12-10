//! Reading an original: what its header says, what is refused, and its decoded pixels.

use std::ffi::c_int;
use std::io::{self, Cursor};
use std::panic::{AssertUnwindSafe, catch_unwind, resume_unwind};

use image::{DynamicImage, ImageDecoder, ImageFormat, ImageReader};
use mozjpeg_sys::{jpeg_common_struct, jpeg_error_mgr};

use crate::job::{Stop, failed, refused};

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Kind {
    Jpeg,
    Png,
}

/// What a file's header says about the picture, read before anything is decoded.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub struct Header {
    pub kind: Kind,
    pub width: u32,
    pub height: u32,
    pub alpha: bool,
    /// A progressive JPEG: the JPEG library keeps every coefficient in memory while it decodes.
    pub progressive: bool,
    /// A PNG of sixteen bits a sample: it is decoded at that depth and then reduced to eight.
    pub deep: bool,
}

impl Header {
    pub fn pixels(&self) -> u64 {
        u64::from(self.width) * u64::from(self.height)
    }

    /// The most memory decoding takes, in bytes, on top of the file itself: the decoded pixels (three
    /// bytes each, four with an alpha channel), for a progressive JPEG the library's coefficients (at
    /// most three components of two bytes per pixel), for a greyscale PNG the copy it is widened
    /// from (one byte per pixel, two with an alpha channel), and for a sixteen-bit PNG the pixels at
    /// that depth (six bytes each, eight with an alpha channel).
    pub fn decode_bytes(&self) -> u64 {
        let per_pixel = match (self.kind, self.progressive || self.deep, self.alpha) {
            (Kind::Jpeg, false, _) => 3,
            (Kind::Jpeg, true, _) => 3 + 6,
            (Kind::Png, false, false) => 3 + 1,
            (Kind::Png, false, true) => 4 + 2,
            (Kind::Png, true, false) => 3 + 6,
            (Kind::Png, true, true) => 4 + 8,
        };
        self.pixels().saturating_mul(per_pixel)
    }

    /// The decoded pixels in bytes: three each, four with an alpha channel.
    pub fn pixel_bytes(&self) -> u64 {
        self.pixels().saturating_mul(if self.alpha { 4 } else { 3 })
    }
}

/// A decoded original: 8-bit RGB, or RGBA when the file has an alpha channel.
pub struct Source {
    pub width: u32,
    pub height: u32,
    pub alpha: bool,
    pub pixels: Vec<u8>,
}

/// The file type from the content; the name plays no part.
fn sniff(bytes: &[u8]) -> Option<Kind> {
    if bytes.starts_with(&[0xFF, 0xD8, 0xFF]) {
        Some(Kind::Jpeg)
    } else if bytes.starts_with(b"\x89PNG\r\n\x1a\n") {
        Some(Kind::Png)
    } else {
        None
    }
}

fn be16(bytes: &[u8], at: usize) -> Option<usize> {
    Some(usize::from(u16::from_be_bytes([
        *bytes.get(at)?,
        *bytes.get(at + 1)?,
    ])))
}

/// Refuses every JPEG this decoder is not known to read faithfully: anything but 8-bit baseline or
/// progressive with one or three components, and RGB stored without a colour transform. Segments
/// that do not follow one another to the first scan are a damaged file, which fails. Only the
/// segments before the first scan are read; whether the picture data is whole is for the decoder to
/// say. Returns the width and height of the frame header and whether the file is progressive.
fn check_jpeg(bytes: &[u8]) -> Result<(u32, u32, bool), Stop> {
    let inexact = || refused("jpeg_not_exact");
    let damaged = || failed("jpeg header unreadable");
    let (mut at, mut frame, mut adobe_transform) = (2, None, None);
    let mut size = (0, 0, false);
    loop {
        if bytes.get(at) != Some(&0xFF) {
            return Err(damaged());
        }
        let marker = *bytes.get(at + 1).ok_or_else(damaged)?;
        match marker {
            0xFF => at += 1,
            0x01 | 0xD0..=0xD8 => at += 2,
            0xD9 | 0xDA => break,
            _ => {
                let len = be16(bytes, at + 2).ok_or_else(damaged)?;
                let segment = bytes.get(at + 4..at + 2 + len).ok_or_else(damaged)?;
                match marker {
                    0xC0..=0xC2 => {
                        let height = be16(segment, 1).ok_or_else(damaged)?;
                        let width = be16(segment, 3).ok_or_else(damaged)?;
                        size = (width, height, marker == 0xC2);
                        frame = Some((segment.first().copied(), segment.get(5).copied()));
                    }
                    0xC3 | 0xC5..=0xC7 | 0xC9..=0xCB | 0xCD..=0xCF => return Err(inexact()),
                    0xEE if segment.starts_with(b"Adobe") => {
                        adobe_transform = segment.get(11).copied()
                    }
                    _ => {}
                }
                at += 2 + len;
            }
        }
    }
    let (width, height, progressive) = size;
    let size = |v: usize| u32::try_from(v).map_err(|_| inexact());
    match frame {
        Some((Some(8), Some(1))) => Ok((size(width)?, size(height)?, progressive)),
        Some((Some(8), Some(3))) if adobe_transform != Some(0) => {
            Ok((size(width)?, size(height)?, progressive))
        }
        Some((Some(8), Some(4))) => Err(refused("cmyk_jpeg")),
        _ => Err(inexact()),
    }
}

/// Reads the header of a PNG. Every kind the format knows is decoded: greyscale, colour and palette,
/// at any bit depth, with an alpha channel or with transparency named for a colour or for palette
/// entries (which is decoded into an alpha channel). Returns the width and height of the header,
/// whether the decoded picture has an alpha channel, and whether it has sixteen bits a sample.
fn check_png(bytes: &[u8]) -> Result<(u32, u32, bool, bool), Stop> {
    let damaged = || failed("png header unreadable");
    if bytes.get(12..16) != Some(b"IHDR".as_slice()) {
        return Err(damaged());
    }
    let (depth, colour) = (
        *bytes.get(24).ok_or_else(damaged)?,
        *bytes.get(25).ok_or_else(damaged)?,
    );
    let known = match colour {
        0 => matches!(depth, 1 | 2 | 4 | 8 | 16),
        3 => matches!(depth, 1 | 2 | 4 | 8),
        2 | 4 | 6 => matches!(depth, 8 | 16),
        _ => false,
    };
    if !known {
        return Err(damaged());
    }
    let (mut at, mut transparency) = (8, false);
    while let Some(head) = bytes.get(at..at + 8) {
        let len = u32::from_be_bytes([head[0], head[1], head[2], head[3]]) as usize;
        match &head[4..8] {
            b"IDAT" => break,
            name => {
                transparency |= name == b"tRNS";
                at = at.saturating_add(len).saturating_add(12);
            }
        }
    }
    let be32 = |at: usize| {
        bytes
            .get(at..at + 4)
            .and_then(|b| b.try_into().ok())
            .map(u32::from_be_bytes)
            .ok_or_else(damaged)
    };
    let (width, height) = (be32(16)?, be32(20)?);
    let alpha = transparency || matches!(colour, 4 | 6);
    Ok((width, height, alpha, depth == 16))
}

/// Reads a file's header and refuses what is not decoded here. Nothing is decoded and no memory is
/// taken for pixels, so the caller can weigh the picture's size before it decodes.
pub fn inspect(bytes: &[u8]) -> Result<Header, Stop> {
    let kind = sniff(bytes).ok_or_else(|| refused("unsupported_format"))?;
    let (width, height, alpha, progressive, deep) = match kind {
        Kind::Jpeg => {
            let (width, height, progressive) = check_jpeg(bytes)?;
            (width, height, false, progressive, false)
        }
        Kind::Png => {
            let (width, height, alpha, deep) = check_png(bytes)?;
            (width, height, alpha, false, deep)
        }
    };
    Ok(Header {
        kind,
        width,
        height,
        alpha,
        progressive,
        deep,
    })
}

/// Decodes an original once; the caller has weighed `header` (from `inspect`) against its limits.
/// Orientation tags and colour profiles are left unapplied (the caller refuses the pictures that
/// need them). A JPEG is read by the libjpeg family with its default settings, into RGB; one whose
/// data the library finds damaged or cut short fails, and bytes after its end marker are not read. A
/// PNG is expanded to eight bits a sample of RGB, or of RGBA when the file has an alpha channel or
/// names transparency: palette entries become their colours, low depths are widened and sixteen bits
/// are reduced; the alpha values are the file's own. A decoder that finds another size than the
/// header gave stops before it takes memory for the pixels.
pub fn decode(bytes: &[u8], header: &Header) -> Result<Source, Stop> {
    let (kind, alpha) = (header.kind, header.alpha);
    let size = (header.width, header.height);
    let other_size = || failed("decode: unexpected picture size");
    let pixels = match kind {
        Kind::Jpeg => decode_jpeg(bytes, size)?.ok_or_else(other_size)?,
        Kind::Png => {
            let mut decoder = png_reader(bytes)
                .into_decoder()
                .map_err(|e| failed(format!("decode: {e}")))?;
            if decoder.dimensions() != size {
                return Err(other_size());
            }
            // The pixels are weighed by the caller, so the decoder gets no allowance of its own for them
            // (the side-data bound of `png_reader` stays: this does not reach the `png` crate).
            let _ = decoder.set_limits(image::Limits::no_limits());
            let decoded =
                DynamicImage::from_decoder(decoder).map_err(|e| failed(format!("decode: {e}")))?;
            if decoded.color().has_alpha() != alpha {
                return Err(failed("decode: unexpected pixel format"));
            }
            if alpha {
                decoded.into_rgba8().into_raw()
            } else {
                decoded.into_rgb8().into_raw()
            }
        }
    };
    let (width, height) = size;
    if width == 0
        || height == 0
        || pixels.len() != width as usize * height as usize * if alpha { 4 } else { 3 }
    {
        return Err(other_size());
    }
    Ok(Source {
        width,
        height,
        alpha,
        pixels,
    })
}

/// What the `png` crate may take while the file is opened: side data (the colour profile above all)
/// and one row of pixels. It is the crate's own default, far above any real profile or row. A profile
/// that inflates beyond it is skipped and the picture is still read; a larger chunk, or a row of more
/// than 16 million pixels, makes the decode fail, and Magento then draws that picture.
const PNG_SIDE_DATA_BYTES: u64 = 64 << 20;

/// The PNG reader of an original. The `png` crate takes its allowance for side data from these limits
/// when the decoder is made, and `set_limits` afterwards does not change it, so the bound is set here;
/// the pixels are weighed by the caller.
fn png_reader(bytes: &[u8]) -> ImageReader<Cursor<&[u8]>> {
    let mut reader = ImageReader::with_format(Cursor::new(bytes), ImageFormat::Png);
    let mut limits = image::Limits::default();
    limits.max_alloc = Some(PNG_SIDE_DATA_BYTES);
    reader.limits(limits);
    reader
}

/// Why the JPEG library stopped reading: it leaves a picture by unwinding with this.
struct JpegStop(&'static str);

/// The library cannot go on: the file is not a JPEG it reads.
extern "C-unwind" fn jpeg_error(_decoder: &mut jpeg_common_struct) {
    resume_unwind(Box::new(JpegStop("decode: jpeg unreadable")));
}

/// A warning (a level below zero) is the library patching over damaged or missing picture data: it
/// would make up the rest and report success, so the first one stops the decoding. The other
/// levels are trace output.
extern "C-unwind" fn jpeg_message(_decoder: &mut jpeg_common_struct, level: c_int) {
    if level < 0 {
        resume_unwind(Box::new(JpegStop("decode: jpeg damaged")));
    }
}

extern "C-unwind" fn jpeg_reset(_decoder: &mut jpeg_common_struct) {}

/// The library's error handling, with a warning as fatal as an error. The library formats messages
/// only on request, and nothing here asks, so the message table stays empty.
fn jpeg_errors() -> jpeg_error_mgr {
    jpeg_error_mgr {
        error_exit: Some(jpeg_error),
        emit_message: Some(jpeg_message),
        output_message: None,
        format_message: None,
        reset_error_mgr: Some(jpeg_reset),
        msg_code: 0,
        msg_parm: Default::default(),
        trace_level: 0,
        num_warnings: 0,
        jpeg_message_table: std::ptr::null(),
        last_jpeg_message: 0,
        addon_message_table: std::ptr::null(),
        first_addon_message: 0,
        last_addon_message: 0,
    }
}

/// The RGB pixels of a JPEG of the expected size; `None` when the library reads another size from
/// the file, before it takes any memory for the picture.
fn decode_jpeg(bytes: &[u8], expected: (u32, u32)) -> Result<Option<Vec<u8>>, Stop> {
    let read = || -> io::Result<Option<Vec<u8>>> {
        let opened = mozjpeg::Decompress::with_err(jpeg_errors()).from_mem(bytes)?;
        let size = |v: usize| u32::try_from(v).map_err(io::Error::other);
        if (size(opened.width())?, size(opened.height())?) != expected {
            return Ok(None);
        }
        let mut started = opened.rgb()?;
        let pixels = started.read_scanlines::<u8>()?;
        started.finish()?;
        Ok(Some(pixels))
    };
    match catch_unwind(AssertUnwindSafe(read)) {
        Ok(read) => read.map_err(|e| failed(format!("decode: {e}"))),
        Err(stop) => match stop.downcast::<JpegStop>() {
            Ok(stop) => Err(failed(stop.0)),
            Err(other) => resume_unwind(other),
        },
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use image::codecs::png::PngEncoder;
    use image::{ExtendedColorType, ImageEncoder};

    /// A 1x1 RGB PNG whose colour profile is `length` zero bytes.
    fn png_with_profile(length: usize) -> Vec<u8> {
        let mut out = Vec::new();
        let mut encoder = PngEncoder::new(&mut out);
        if let Err(e) = encoder.set_icc_profile(vec![0; length]) {
            unreachable!("test profile must be accepted: {e}");
        }
        if let Err(e) = encoder.write_image(&[1, 2, 3], 1, 1, ExtendedColorType::Rgb8) {
            unreachable!("test picture must encode: {e}");
        }
        out
    }

    /// The length of the colour profile the PNG reader hands out, if it hands one out.
    fn profile_length(bytes: &[u8]) -> Option<usize> {
        match png_reader(bytes).into_decoder() {
            Ok(mut decoder) => match decoder.icc_profile() {
                Ok(profile) => profile.map(|profile| profile.len()),
                Err(e) => unreachable!("test profile must be readable: {e}"),
            },
            Err(e) => unreachable!("test picture must open: {e}"),
        }
    }

    #[test]
    fn png_side_data_is_bounded_before_the_decoder_opens() {
        assert_eq!(profile_length(&png_with_profile(1 << 20)), Some(1 << 20));
        assert_eq!(profile_length(&png_with_profile(80 << 20)), None);
    }
}
